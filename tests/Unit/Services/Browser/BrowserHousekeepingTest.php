<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Browser;

use App\Events\CrawlIncidentOccurred;
use App\Models\CrawlEvent;
use App\Services\Browser\BrowserHousekeeping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

final class BrowserHousekeepingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setDefaultDriver('array');
        Cache::store('array')->flush();
        Event::fake([CrawlIncidentOccurred::class]);
        config()->set([
            'javmeta_browser.housekeeping_enabled' => true,
            'javmeta_browser.flaresolverr_url' => 'http://flare.test/v1',
            'javmeta_browser.playwright_url' => 'http://pw.test',
            'javmeta_browser.session_max_age_minutes' => 10,
            'javmeta_browser.alert_sessions_open' => 20,
            'javmeta_browser.alert_playwright_queued' => 50,
            'javmeta_browser.alert_playwright_rss_mb' => 1500,
            'javmeta_browser.config_api_client_ms' => 1000,
        ]);
    }

    /**
     * @param list<string> $sessions
     * @param array<string, mixed> $health
     */
    private function fakeServices(array &$sessions, array &$health): void
    {
        Http::fake([
            'flare.test/*' => static function (Request $request) use (&$sessions) {
                $cmd = $request['cmd'] ?? '';
                if ($cmd === 'sessions.list') {
                    return Http::response(['status' => 'ok', 'sessions' => $sessions]);
                }
                if ($cmd === 'sessions.destroy') {
                    $sessions = array_values(array_diff($sessions, [$request['session']]));

                    return Http::response(['status' => 'ok']);
                }

                return Http::response([], 400);
            },
            'pw.test/health' => static function () use (&$health) {
                return Http::response($health + ['ok' => true, 'queued' => 1, 'in_flight' => 2, 'rss_mb' => 300]);
            },
        ]);
    }

    public function test_it_does_nothing_when_disabled_or_no_service_is_configured(): void
    {
        Http::fake();
        config()->set('javmeta_browser.housekeeping_enabled', false);
        self::assertNull(app(BrowserHousekeeping::class)->run());

        config()->set(['javmeta_browser.housekeeping_enabled' => true, 'javmeta_browser.flaresolverr_url' => '', 'javmeta_browser.playwright_url' => '']);
        self::assertNull(app(BrowserHousekeeping::class)->run());
        Http::assertNothingSent();
    }

    public function test_a_session_is_destroyed_only_after_it_has_been_seen_for_the_maximum_age(): void
    {
        Carbon::setTestNow('2026-11-29 10:00:00');
        $sessions = ['a', 'b'];
        $health = [];
        $this->fakeServices($sessions, $health);
        $housekeeping = app(BrowserHousekeeping::class);

        $first = $housekeeping->run();
        self::assertSame(2, $first['sessions_open']);
        self::assertSame(0, $first['sessions_destroyed']);

        Carbon::setTestNow('2026-11-29 10:05:00');
        $sessions[] = 'c';
        self::assertSame(0, $housekeeping->run()['sessions_destroyed']);

        Carbon::setTestNow('2026-11-29 10:10:00');
        $third = $housekeeping->run();
        self::assertSame(2, $third['sessions_destroyed']);
        self::assertSame(1, $third['sessions_open']);
        self::assertSame(['c'], $sessions);

        $again = $housekeeping->run();
        self::assertSame(0, $again['sessions_destroyed']);
        self::assertSame(1, $again['sessions_open']);
        Carbon::setTestNow();
    }

    public function test_it_destroys_at_most_the_bounded_number_of_sessions_per_run(): void
    {
        Carbon::setTestNow('2026-11-29 10:00:00');
        $sessions = array_map(static fn(int $i): string => "s{$i}", range(1, BrowserHousekeeping::MAX_DESTROYED_PER_RUN + 5));
        $health = [];
        $this->fakeServices($sessions, $health);
        $housekeeping = app(BrowserHousekeeping::class);
        $housekeeping->run();

        Carbon::setTestNow('2026-11-29 10:11:00');
        self::assertSame(BrowserHousekeeping::MAX_DESTROYED_PER_RUN, $housekeeping->run()['sessions_destroyed']);
        self::assertCount(5, $sessions);
        Carbon::setTestNow();
    }

    public function test_failed_destroy_requests_are_bounded_too(): void
    {
        Carbon::setTestNow('2026-11-29 10:00:00');
        $sessions = array_map(static fn(int $i): string => "s{$i}", range(1, 120));
        $destroyCalls = 0;
        Http::fake([
            'flare.test/*' => static function (Request $request) use (&$sessions, &$destroyCalls) {
                if (($request['cmd'] ?? '') === 'sessions.list') {
                    return Http::response(['status' => 'ok', 'sessions' => $sessions]);
                }
                $destroyCalls++;

                return Http::response(['status' => 'error'], 500);
            },
            'pw.test/health' => Http::response(['queued' => 0, 'in_flight' => 0, 'rss_mb' => 1]),
        ]);
        config()->set('javmeta_browser.alert_sessions_open', 0);
        $housekeeping = app(BrowserHousekeeping::class);
        $housekeeping->run();

        Carbon::setTestNow('2026-11-29 10:11:00');
        $snapshot = $housekeeping->run();

        self::assertSame(BrowserHousekeeping::MAX_DESTROYED_PER_RUN, $destroyCalls);
        self::assertSame(0, $snapshot['sessions_destroyed']);
        self::assertSame(120, $snapshot['sessions_open']);
        Carbon::setTestNow();
    }

    public function test_an_unreadable_figure_keeps_the_breach_state_so_the_event_does_not_repeat(): void
    {
        $sessions = [];
        $health = ['queued' => 60];
        $this->fakeServices($sessions, $health);
        $housekeeping = app(BrowserHousekeeping::class);
        $housekeeping->run();

        $health = ['queued' => 'unreadable'];
        self::assertNull($housekeeping->run()['playwright_queued']);

        $health = ['queued' => 60];
        $housekeeping->run();

        Event::assertDispatchedTimes(CrawlIncidentOccurred::class, 1);
    }

    public function test_it_records_the_playwright_status(): void
    {
        $sessions = [];
        $health = ['queued' => 7, 'in_flight' => 3, 'rss_mb' => 410.5];
        $this->fakeServices($sessions, $health);

        $snapshot = app(BrowserHousekeeping::class)->run();

        self::assertSame(7, $snapshot['playwright_queued']);
        self::assertSame(3, $snapshot['playwright_active']);
        self::assertSame(410.5, $snapshot['playwright_rss_mb']);
        self::assertSame($snapshot, app(BrowserHousekeeping::class)->snapshot());
    }

    public function test_an_unreachable_service_is_reported_as_unknown_and_nothing_is_destroyed(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $snapshot = app(BrowserHousekeeping::class)->run();

        self::assertNull($snapshot['sessions_open']);
        self::assertSame(0, $snapshot['sessions_destroyed']);
        self::assertNull($snapshot['playwright_queued']);
    }

    public function test_a_threshold_event_is_written_once_per_breach_and_again_after_recovery(): void
    {
        $sessions = [];
        $health = ['queued' => 80];
        $this->fakeServices($sessions, $health);
        $housekeeping = app(BrowserHousekeeping::class);

        $housekeeping->run();
        $housekeeping->run();
        Event::assertDispatchedTimes(CrawlIncidentOccurred::class, 1);
        Event::assertDispatched(CrawlIncidentOccurred::class, static fn(CrawlIncidentOccurred $e): bool => $e->kind === CrawlEvent::KIND_BROWSER_THRESHOLD
            && $e->detail['metric'] === 'playwright_queued' && $e->detail['value'] === 80 && $e->detail['threshold'] === 50);

        $health = ['queued' => 1];
        $housekeeping->run();
        $health = ['queued' => 90];
        $housekeeping->run();
        Event::assertDispatchedTimes(CrawlIncidentOccurred::class, 2);
    }

    public function test_a_zero_threshold_turns_that_check_off(): void
    {
        config()->set('javmeta_browser.alert_playwright_queued', 0);
        $sessions = [];
        $health = ['queued' => 500];
        $this->fakeServices($sessions, $health);

        app(BrowserHousekeeping::class)->run();

        Event::assertNotDispatched(CrawlIncidentOccurred::class);
    }

    public function test_the_snapshot_is_null_before_the_first_run(): void
    {
        self::assertNull(app(BrowserHousekeeping::class)->snapshot());
    }
}

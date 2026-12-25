<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use App\Models\Source;
use App\Observability\MetricStreams;
use App\Repositories\ObservabilityServiceRepository;
use App\Services\Crawl\CrawlQueueCensus;
use App\Services\Observability\SourceDrainMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Per-source drain gauges from real queue rows and fetch attempts, including the rows that must not count. */
final class SourceDrainMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-02T12:34:00Z'));
    }

    public function test_completed_detail_rows_and_hours_to_drain_use_the_census_pending_figure(): void
    {
        $done = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $done->id, 'ok', 200, null);
        $this->insertAttempt('alpha', $done->id, 'ok', 200, null);
        $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_PENDING);
        $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_PENDING);
        $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_RETRY_PENDING);
        $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_CLAIMED);
        $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_FAILED);
        $pendingWithAttempt = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_PENDING);
        $this->insertAttempt('alpha', $pendingWithAttempt->id, 'ok', 200, null);
        $old = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $old->id, 'ok', 200, null, now()->subHour()->subSecond());
        $errored = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $errored->id, 'error', 500, 'network');
        $listing = $this->queue('alpha', CrawlQueue::KIND_LISTING, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $listing->id, 'ok', 200, null);
        $performer = $this->queue('alpha', CrawlQueue::KIND_PERFORMER_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $performer->id, 'ok', 200, null);
        $boundary = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $boundary->id, 'ok', 200, null, now()->subHour());
        $this->insertAttempt('alpha', null, 'ok', 200, null);

        $beta = $this->queue('beta', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('beta', $beta->id, 'ok', 200, null);
        $this->queue('gamma', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_PENDING);

        $census = new CrawlQueueCensus();
        self::assertSame(5, $census->coverageBySource()['alpha']['detail_pending']);
        self::assertSame(0, $census->coverageBySource()['beta']['detail_pending']);

        $reads = 0;
        DB::listen(static function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'group by "source_slug", "kind", "claimed_lane", "status"') ? 1 : 0;
        });
        $points = app(SourceDrainMetrics::class)->points($census);

        self::assertSame(0, $reads);
        self::assertSame(2, $this->value($points, 'source_detail_done_1h', 'alpha'));
        self::assertSame(2.5, $this->value($points, 'source_detail_hours_to_drain', 'alpha'));
        self::assertSame(1, $this->value($points, 'source_detail_done_1h', 'beta'));
        self::assertSame(0, $this->value($points, 'source_detail_hours_to_drain', 'beta'));
        self::assertNull($this->value($points, 'source_detail_done_1h', 'gamma'));
        self::assertNull($this->value($points, 'source_detail_hours_to_drain', 'gamma'));
    }

    public function test_rate_limited_attempts_count_http_429_or_the_rate_limited_code_once_each(): void
    {
        $this->insertAttempt('alpha', null, 'error', 429, 'blocked');
        $this->insertAttempt('alpha', null, 'error', 503, 'rate_limited');
        $this->insertAttempt('alpha', null, 'error', 429, 'rate_limited');
        $this->insertAttempt('alpha', null, 'skipped', 429, null);
        $this->insertAttempt('alpha', null, 'error', 429, 'rate_limited', now()->subHour());
        $this->insertAttempt('alpha', null, 'error', 429, 'timeout', now()->subHour()->subSecond());
        $this->insertAttempt('alpha', null, 'error', 500, 'network');
        $this->insertAttempt('alpha', null, 'ok', 200, null);
        $this->insertAttempt('beta', null, 'error', null, 'rate_limited');
        CrawlEvent::query()->create([
            'source_slug' => 'alpha',
            'kind' => CrawlEvent::KIND_RATE_LIMITED,
            'url' => null,
            'detail' => [],
            'created_at' => now()->subMinutes(5),
        ]);

        $points = app(SourceDrainMetrics::class)->points(new CrawlQueueCensus());

        self::assertSame(5, $this->value($points, 'source_rate_limited_attempts_1h', 'alpha'));
        self::assertSame(1, $this->value($points, 'source_rate_limited_attempts_1h', 'beta'));
        self::assertNull($this->value($points, 'source_detail_done_1h', 'alpha'));
        self::assertNull($this->value($points, 'source_detail_hours_to_drain', 'alpha'));
    }

    public function test_an_empty_queue_publishes_no_drain_point(): void
    {
        self::assertSame([], app(SourceDrainMetrics::class)->points(new CrawlQueueCensus()));
    }

    public function test_the_hour_window_is_served_by_the_created_at_index(): void
    {
        $indexes = collect(Schema::getIndexes('crawl_fetch_attempts'));
        self::assertTrue($indexes->contains(static fn(array $index): bool => $index['columns'] === ['created_at']));
        self::assertTrue($indexes->contains(static fn(array $index): bool => $index['columns'] === ['source_slug', 'created_at']));
        self::assertTrue(Schema::hasIndex('crawl_events', 'crawl_events_created_at_idx'));

        $done = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $done->id, 'ok', 200, null);
        $this->insertAttempt('alpha', null, 'error', 429, 'rate_limited');

        $captured = [];
        DB::listen(static function ($query) use (&$captured): void {
            if (str_contains($query->sql, 'crawl_fetch_attempts') || str_contains($query->sql, '"crawl_queue"')) {
                $captured[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
        $since = now()->subHour();
        app(ObservabilityServiceRepository::class)->detailRowsCompletedSince($since);
        app(ObservabilityServiceRepository::class)->rateLimitedAttemptsSince($since);

        $attemptPlans = 0;
        $queuePlans = 0;
        foreach ($captured as $query) {
            $plan = DB::select('explain query plan ' . $query['sql'], $query['bindings']);
            $detail = implode(' | ', array_map(static fn(object $row): string => (string) $row->detail, $plan));
            if (str_contains($query['sql'], 'crawl_fetch_attempts')) {
                $attemptPlans++;
                self::assertStringContainsString(
                    'SEARCH crawl_fetch_attempts USING INDEX crawl_fetch_attempts_created_at_index (created_at>?)',
                    $detail,
                    $query['sql'] . ' => ' . $detail,
                );
            }
            if (str_contains($query['sql'], '"crawl_queue"')) {
                $queuePlans++;
                self::assertStringContainsString('PRIMARY KEY', $detail, $query['sql'] . ' => ' . $detail);
            }
        }
        self::assertSame(3, $attemptPlans);
        self::assertSame(1, $queuePlans);
    }

    public function test_the_publisher_sends_the_drain_gauges_for_the_queue_family(): void
    {
        Source::factory()->create(['slug' => 'alpha']);
        $done = $this->queue('alpha', CrawlQueue::KIND_DETAIL, CrawlQueue::STATUS_DONE);
        $this->insertAttempt('alpha', $done->id, 'ok', 200, null);
        $this->insertAttempt('alpha', null, 'error', 429, 'rate_limited');
        config()->set([
            'openobserve.enabled' => true,
            'openobserve.url' => 'http://openobserve.test',
            'openobserve.org' => 'default',
            'openobserve.email' => 'root@javmeta.local',
            'openobserve.password' => 'secret',
            'openobserve.timeout' => 1,
        ]);
        Http::fake(['openobserve.test/*' => Http::response(['code' => 200], 200)]);

        $this->artisan('obs:publish-metrics')->assertSuccessful();

        Http::assertSent(function ($request): bool {
            $body = $request->body();

            return str_contains($body, 'javmeta_source_detail_done_1h')
                && str_contains($body, 'javmeta_source_detail_hours_to_drain')
                && str_contains($body, 'javmeta_source_rate_limited_attempts_1h')
                && str_contains($body, 'javmeta_crawl_coverage_detail_pending');
        });
    }

    /**
     * @param list<array{name: string, value: float|int, labels?: array<string, string>}> $points
     */
    private function value(array $points, string $name, string $source): float|int|null
    {
        foreach ($points as $point) {
            if ($point['name'] === MetricStreams::NAMES[$name] && ($point['labels']['source'] ?? null) === $source) {
                return $point['value'];
            }
        }

        return null;
    }

    private function queue(string $source, string $kind, string $status): CrawlQueue
    {
        return CrawlQueue::factory()->create([
            'source_slug' => $source,
            'kind' => $kind,
            'status' => $status,
            'url' => 'https://example.test/' . $source . '/' . $kind . '/' . $status . '/' . fake()->unique()->numerify('####'),
        ]);
    }

    private function insertAttempt(string $source, ?int $queueId, string $outcome, ?int $status, ?string $code, ?\DateTimeInterface $at = null): void
    {
        $at ??= now()->subMinutes(5);
        DB::table('crawl_fetch_attempts')->insert([
            'created_at' => $at,
            'source_slug' => $source,
            'crawl_queue_id' => $queueId,
            'url_hash' => hash('sha256', $source . '|' . $queueId . '|' . $outcome . '|' . $status . '|' . $code . '|' . $at->getTimestamp() . '|' . random_int(1, PHP_INT_MAX)),
            'method' => 'http',
            'started_at' => $at,
            'duration_ms' => 10,
            'http_status' => $status,
            'outcome' => $outcome,
            'error_code' => $code,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Jobs\FetchDetailJob;
use App\Enums\CrawlErrorCode;
use App\Models\CrawlQueue;
use App\Models\Source;
use App\Observability\Sentry\CrawlFailureReporter;
use App\Services\Crawl\CrawlQueueService;
use App\Services\Crawl\SourceActivityRecorder;
use App\Services\Crawl\SourceThrottle;
use App\Services\Crawler\CrawlerxClient;
use App\Services\Crawler\CrawlerxFetchResult;
use App\Services\Normalize\SourceNormalizerRegistry;
use App\Observability\Sentry\SentryScrubber;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Queue\TimeoutExceededException;
use Mockery;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Severity;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Tests\Support\RecordingSentryTransport;
use Tests\TestCase;

final class SentryReportingTest extends TestCase
{
    use RefreshDatabase;

    private HubInterface $previousHub;

    private Hub $testHub;

    private RecordingSentryTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousHub = SentrySdk::getCurrentHub();
        $this->transport = new RecordingSentryTransport();
        config()->set([
            'sentry.dsn' => 'https://public@example.test/1',
            'sentry.role' => 'api',
            'sentry.node' => 'test-node',
            'sentry.before_send' => [SentryScrubber::class, 'beforeSend'],
            'sentry.before_breadcrumb' => [SentryScrubber::class, 'beforeBreadcrumb'],
            'logging.default' => 'single',
            'openobserve.enabled' => false,
        ]);

        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.test/1',
            'before_send' => [SentryScrubber::class, 'beforeSend'],
            'before_breadcrumb' => [SentryScrubber::class, 'beforeBreadcrumb'],
        ])->setTransport($this->transport)->getClient();

        $this->testHub = new Hub($client);
        SentrySdk::setCurrentHub($this->testHub);
        $this->app->instance(HubInterface::class, $this->testHub);
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);

        parent::tearDown();
    }

    public function test_api_exception_is_sent_once_with_the_api_role_tag(): void
    {
        config()->set('sentry.role', 'api');
        Route::get('/__sentry-api-failure', static function (): never {
            throw new RuntimeException('API operation failed');
        });

        $this->get('/__sentry-api-failure')->assertInternalServerError();

        self::assertCount(1, $this->transport->events);
        self::assertSame('api', $this->transport->events[0]->getTags()['role'] ?? null);
    }

    public function test_failed_crawl_job_is_sent_once_with_source_error_code_and_fingerprint(): void
    {
        config()->set('sentry.role', 'worker');
        Source::factory()->create(['slug' => 'sample-source']);
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'sample-source',
            'kind' => CrawlQueue::KIND_DETAIL,
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 1,
            'max_attempts' => 3,
            'started_at' => now(),
        ]);
        $exception = new RuntimeException('Queue job failed');

        (new FetchDetailJob($row->id))->failed($exception);
        report($exception);
        logger()->error('Queue job failure was recorded.');

        self::assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        self::assertSame('worker', $event->getTags()['role'] ?? null);
        self::assertSame('test-node', $event->getTags()['node'] ?? null);
        self::assertSame('sample-source', $event->getTags()['source'] ?? null);
        self::assertSame(CrawlQueue::KIND_DETAIL, $event->getTags()['crawl_kind'] ?? null);
        self::assertSame('worker_failed', $event->getTags()['error_code'] ?? null);
        self::assertSame(['worker_failed', 'sample-source'], $event->getFingerprint());
    }

    public function test_classified_crawl_failure_is_sent_with_source_kind_and_error_code(): void
    {
        config()->set('sentry.role', 'worker');
        Source::factory()->create(['slug' => 'classified-source']);
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'classified-source',
            'kind' => CrawlQueue::KIND_DETAIL,
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 0,
            'max_attempts' => 3,
        ]);
        $client = Mockery::mock(CrawlerxClient::class);
        $client->shouldReceive('fetchQueueRow')->once()->with(Mockery::on(fn(CrawlQueue $candidate): bool => $candidate->is($row)))->andReturn(
            CrawlerxFetchResult::failure('blocked', 'Request failed at https://source.example/item?api_key=private', true),
        );
        (new FetchDetailJob($row->id))->handle(
            $client,
            new SourceNormalizerRegistry([]),
            new SourceActivityRecorder(),
            new SourceThrottle(),
        );

        self::assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        self::assertSame('worker', $event->getTags()['role'] ?? null);
        self::assertSame('test-node', $event->getTags()['node'] ?? null);
        self::assertSame('classified-source', $event->getTags()['source'] ?? null);
        self::assertSame(CrawlQueue::KIND_DETAIL, $event->getTags()['crawl_kind'] ?? null);
        self::assertSame('blocked', $event->getTags()['error_code'] ?? null);
        self::assertSame(['blocked', 'classified-source'], $event->getFingerprint());
        self::assertEquals(Severity::warning(), $event->getLevel());
        self::assertStringNotContainsString('api_key=private', $event->getExceptions()[0]->getValue());
    }

    public function test_expected_source_failures_are_warnings_and_group_by_code_and_source_across_urls(): void
    {
        $reporter = new CrawlFailureReporter($this->testHub);
        $reporter->report(
            new RuntimeException('Fetch budget exhausted for URL [https://missav.example/item/one].'),
            'missav',
            CrawlQueue::KIND_LISTING,
            CrawlErrorCode::Timeout->value,
        );
        $reporter->report(
            new RuntimeException('Fetch budget exhausted for URL [https://missav.example/item/two].'),
            'missav',
            CrawlQueue::KIND_LISTING,
            CrawlErrorCode::Timeout->value,
        );
        $reporter->report(
            new RuntimeException('All fetch methods exhausted for URL [https://tokyohot.example/list].'),
            'tokyohot',
            CrawlQueue::KIND_LISTING,
            CrawlErrorCode::Network->value,
        );
        $reporter->report(
            new RuntimeException('S1 listing page is blocked or unavailable.'),
            's1',
            CrawlQueue::KIND_LISTING,
            CrawlErrorCode::Blocked->value,
        );

        self::assertCount(4, $this->transport->events);
        foreach ($this->transport->events as $event) {
            self::assertEquals(Severity::warning(), $event->getLevel());
        }
        self::assertSame(['timeout', 'missav'], $this->transport->events[0]->getFingerprint());
        self::assertSame($this->transport->events[0]->getFingerprint(), $this->transport->events[1]->getFingerprint());
        self::assertSame(['network', 'tokyohot'], $this->transport->events[2]->getFingerprint());
        self::assertSame(['blocked', 's1'], $this->transport->events[3]->getFingerprint());
    }

    public function test_stale_started_crawl_is_sent_with_worker_lost_tags(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');

        config()->set('sentry.role', 'scheduler');
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'stale-source',
            'kind' => CrawlQueue::KIND_GALLERY,
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 1,
            'max_attempts' => 3,
            'claimed_at' => now()->subHour(),
            'started_at' => now()->subHour(),
        ]);

        self::assertSame(1, app(CrawlQueueService::class)->reclaimStaleClaimed(900));

        self::assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        self::assertSame('scheduler', $event->getTags()['role'] ?? null);
        self::assertSame('stale-source', $event->getTags()['source'] ?? null);
        self::assertSame(CrawlQueue::KIND_GALLERY, $event->getTags()['crawl_kind'] ?? null);
        self::assertSame('worker_lost', $event->getTags()['error_code'] ?? null);
        self::assertSame(['worker_lost', 'stale-source'], $event->getFingerprint());
    }

    public function test_stale_unstarted_crawl_is_sent_with_worker_lost_tags(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');

        config()->set('sentry.role', 'scheduler');
        CrawlQueue::factory()->create([
            'source_slug' => 'stale-unstarted-source',
            'kind' => CrawlQueue::KIND_LISTING,
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 0,
            'max_attempts' => 3,
            'claimed_at' => now()->subSeconds(18_001),
            'started_at' => null,
        ]);

        self::assertSame(1, app(CrawlQueueService::class)->reclaimStaleClaimed(900));

        self::assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        self::assertSame('scheduler', $event->getTags()['role'] ?? null);
        self::assertSame('stale-unstarted-source', $event->getTags()['source'] ?? null);
        self::assertSame(CrawlQueue::KIND_LISTING, $event->getTags()['crawl_kind'] ?? null);
        self::assertSame('worker_lost', $event->getTags()['error_code'] ?? null);
        self::assertSame(['worker_lost', 'stale-unstarted-source'], $event->getFingerprint());
    }

    public function test_timeout_failure_uses_timeout_error_code(): void
    {
        Source::factory()->create(['slug' => 'timeout-source']);
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'timeout-source',
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 1,
            'max_attempts' => 3,
            'started_at' => now(),
        ]);

        (new FetchDetailJob($row->id))->failed(new TimeoutExceededException('Worker timed out'));

        self::assertCount(1, $this->transport->events);
        self::assertSame('timeout', $this->transport->events[0]->getTags()['error_code'] ?? null);
        self::assertNotEquals(Severity::warning(), $this->transport->events[0]->getLevel());
    }

    public function test_non_claimed_crawl_row_does_not_report_an_event(): void
    {
        Source::factory()->create(['slug' => 'pending-source']);
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'pending-source',
            'status' => CrawlQueue::STATUS_PENDING,
        ]);

        (new FetchDetailJob($row->id))->failed(new RuntimeException('stale queue job'));

        self::assertCount(0, $this->transport->events);
    }

    public function test_scheduler_command_exception_is_sent_with_scheduler_role(): void
    {
        config()->set('sentry.role', 'scheduler');
        $schedule = new Schedule();
        $schedule->call(static function (): never {
            throw new RuntimeException('Scheduled operation failed');
        })->everyMinute();
        $this->app->instance(Schedule::class, $schedule);

        $this->artisan('schedule:run');

        self::assertCount(1, $this->transport->events);
        self::assertSame('scheduler', $this->transport->events[0]->getTags()['role'] ?? null);
    }

    public function test_mcp_process_exception_is_sent_with_mcp_role_and_node_tags(): void
    {
        config()->set('sentry.role', 'mcp');

        report(new RuntimeException('MCP request failed'));

        self::assertCount(1, $this->transport->events);
        self::assertSame('mcp', $this->transport->events[0]->getTags()['role'] ?? null);
        self::assertSame('test-node', $this->transport->events[0]->getTags()['node'] ?? null);
    }

    public function test_empty_dsn_leaves_client_unbound_and_reporting_sends_no_http_event(): void
    {
        config()->set('sentry.dsn', '');
        $hub = new Hub();
        SentrySdk::setCurrentHub($hub);
        $this->app->instance(HubInterface::class, $hub);

        self::assertNull($hub->getClient());
        report(new RuntimeException('Sentry is disabled.'));
        $this->artisan('javmeta:sentry-test')
            ->expectsOutputToContain('Sentry is disabled; no event was sent.')
            ->assertFailed();

        self::assertCount(0, $this->transport->events);
    }

    public function test_sentry_test_command_fails_without_an_event_id(): void
    {
        $client = Mockery::mock(ClientInterface::class);
        $hub = Mockery::mock(HubInterface::class);
        $scope = Mockery::mock(Scope::class);
        $scope->shouldReceive('setTag')->once()->with('role', 'api')->andReturnSelf();
        $scope->shouldReceive('setTag')->once()->with('node', 'test-node')->andReturnSelf();
        $scope->shouldReceive('setTag')->once()->with('test_event', 'true')->andReturnSelf();
        $hub->shouldReceive('getClient')->once()->andReturn($client);
        $hub->shouldReceive('withScope')->once()->andReturnUsing(function (callable $callback) use ($scope): void {
            $callback($scope);
        });
        $hub->shouldReceive('captureMessage')->once()->withArgs(static function (string $message, Severity $level): bool {
            return $message === 'Javmeta Sentry integration test event' && (string) $level === (string) Severity::info();
        })->andReturn(null);
        $this->app->instance(HubInterface::class, $hub);

        $this->artisan('javmeta:sentry-test')
            ->expectsOutputToContain('Sentry did not return an event ID.')
            ->assertFailed();
    }

    public function test_sentry_test_command_prints_event_id_without_the_dsn(): void
    {
        $this->artisan('javmeta:sentry-test')
            ->expectsOutputToContain('Sentry test event ID:')
            ->assertSuccessful();

        self::assertCount(1, $this->transport->events);
        self::assertSame('api', $this->transport->events[0]->getTags()['role'] ?? null);
        // The integration test event is deliberate, so it must not look like an error in Sentry.
        self::assertEquals(Severity::info(), $this->transport->events[0]->getLevel());
        self::assertSame('test-node', $this->transport->events[0]->getTags()['node'] ?? null);
        self::assertSame('true', $this->transport->events[0]->getTags()['test_event'] ?? null);
        self::assertStringNotContainsString('https://public@example.test/1', Artisan::output());
    }
}

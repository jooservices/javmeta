<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Models\CrawlQueue;
use App\Models\Source;
use App\Services\Crawl\FeedPoolDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class FeedPoolFairnessTest extends TestCase
{
    use RefreshDatabase;

    private const array KINDS = [
        CrawlQueue::KIND_LISTING,
        CrawlQueue::KIND_DETAIL,
        CrawlQueue::KIND_PERFORMER_LISTING,
        CrawlQueue::KIND_PERFORMER_DETAIL,
        CrawlQueue::KIND_GALLERY,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-02T12:34:00Z');
        config([
            'javmeta_queues.browser_sources' => [],
            'javmeta_queues.per_source_inflight' => 1000,
            'javmeta_queues.pacing_horizon_seconds' => 60,
            'javmeta_queues.feed_interval_seconds' => 10,
        ]);
        Queue::fake();
    }

    public function test_one_run_serves_every_queue_with_due_rows_when_the_first_queues_could_use_the_whole_budget(): void
    {
        config(['javmeta_queues.feed_pool_limit' => 60]);
        foreach (self::KINDS as $kind) {
            $this->backlog($kind, 20);
        }

        $this->artisan('crawler:feed-pool')->assertSuccessful();

        self::assertSame(array_fill_keys(self::KINDS, 2), $this->claimedByKind());
    }

    public function test_the_share_of_a_queue_that_runs_out_of_rows_goes_to_the_others(): void
    {
        config(['javmeta_queues.feed_pool_limit' => 60]);
        $this->backlog(CrawlQueue::KIND_DETAIL, 1);
        $this->backlog(CrawlQueue::KIND_GALLERY, 20);

        $this->artisan('crawler:feed-pool')->assertSuccessful();

        self::assertSame(1, $this->claimedByKind()[CrawlQueue::KIND_DETAIL]);
        self::assertSame(9, $this->claimedByKind()[CrawlQueue::KIND_GALLERY]);
    }

    public function test_a_queue_at_its_depth_limit_leaves_its_share_to_the_others(): void
    {
        config([
            'javmeta_queues.feed_pool_limit' => 60,
            'javmeta_queues.depth_limit' => 20,
            'queue.default' => 'redis',
            'queue.connections.redis.driver' => 'redis',
            'queue.connections.redis.connection' => 'default',
        ]);
        $redis = Mockery::mock();
        $redis->shouldReceive('llen')->andReturnUsing(static fn(string $key): int => $key === 'queues:detail' ? 19 : 0);
        Redis::shouldReceive('connection')->andReturn($redis);
        $this->backlog(CrawlQueue::KIND_DETAIL, 20);
        $this->backlog(CrawlQueue::KIND_GALLERY, 20);

        $this->artisan('crawler:feed-pool')->assertSuccessful();

        self::assertSame(1, $this->claimedByKind()[CrawlQueue::KIND_DETAIL]);
        self::assertSame(9, $this->claimedByKind()[CrawlQueue::KIND_GALLERY]);
    }

    #[TestWith(['array'])]
    #[TestWith(['database'])]
    public function test_a_budget_smaller_than_the_number_of_queues_reaches_every_queue_over_the_next_runs(string $cacheStore): void
    {
        config(['javmeta_queues.feed_pool_limit' => 12, 'cache.default' => $cacheStore]);
        foreach (self::KINDS as $kind) {
            $this->backlog($kind, 20);
        }
        $start = now();

        for ($run = 0; $run < 5; $run++) {
            $this->travelTo($start->copy()->addSeconds($run * 10));
            $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
        }

        self::assertSame(array_fill_keys(self::KINDS, 2), $this->claimedByKind());
    }

    public function test_the_retry_lane_reaches_every_queue_although_it_gets_less_than_one_row_per_run(): void
    {
        config(['javmeta_queues.retry.feed_pool_limit' => 5, 'javmeta_queues.retry.per_source_inflight' => 100]);
        foreach (self::KINDS as $kind) {
            $this->backlog($kind, 5, CrawlQueue::STATUS_RETRY_PENDING);
        }
        $start = now();

        for ($run = 0; $run < 6; $run++) {
            $this->travelTo($start->copy()->addSeconds($run * 10));
            $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
        }

        self::assertSame(array_fill_keys(self::KINDS, 1), $this->claimedByKind());
    }

    /** @param list<int> $seconds */
    #[DataProvider('runTimes')]
    public function test_the_dispatch_rate_follows_the_limit_whatever_the_time_between_two_runs(array $seconds, int $expected): void
    {
        config(['javmeta_queues.feed_pool_limit' => 60]);
        foreach (self::KINDS as $kind) {
            $this->backlog($kind, 60);
        }
        $start = now();

        foreach ($seconds as $second) {
            $this->travelTo($start->copy()->addSeconds($second));
            $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
        }

        self::assertSame($expected, array_sum($this->claimedByKind()));
    }

    /** @return array<string, array{list<int>, int}> */
    public static function runTimes(): array
    {
        return [
            'on time' => [[0, 10, 20, 30, 40, 50], 60],
            'runs that take 22 seconds' => [[0, 25, 50, 75], 85],
            'a skipped run' => [[0, 10, 40, 50], 60],
            'a long stop gives one minute of work, not the whole gap' => [[0, 3600], 70],
        ];
    }

    public function test_a_run_that_another_feeder_blocks_does_not_spend_the_budget(): void
    {
        config(['javmeta_queues.feed_pool_limit' => 60]);
        $this->backlog(CrawlQueue::KIND_DETAIL, 60);
        $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();

        $this->travel(10)->seconds();
        $lock = Cache::lock('javmeta:crawl:feed-pool:interval-lock', 60);
        self::assertTrue($lock->get());
        $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
        $lock->release();
        $this->travel(5)->seconds();
        $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();

        self::assertSame(25, $this->claimedByKind()[CrawlQueue::KIND_DETAIL]);
    }

    public function test_the_kinds_of_one_source_share_its_request_budget_and_its_gap(): void
    {
        config(['javmeta_queues.feed_pool_limit' => 600]);
        $this->source('slow', 10.0);
        foreach ([CrawlQueue::KIND_DETAIL, CrawlQueue::KIND_GALLERY] as $kind) {
            CrawlQueue::factory()->count(20)->create(['source_slug' => 'slow', 'kind' => $kind]);
        }

        $this->artisan('crawler:feed-pool')->assertSuccessful();

        self::assertSame(3, $this->claimedByKind()[CrawlQueue::KIND_DETAIL]);
        self::assertSame(3, $this->claimedByKind()[CrawlQueue::KIND_GALLERY]);
        $delays = collect(Queue::pushedJobs())->flatten(1)->map(static fn(array $pushed): int => (int) $pushed['job']->delay)->sort()->values()->all();
        self::assertSame([0, 10, 20, 30, 40, 50], $delays);
    }

    public function test_a_source_with_one_free_request_per_run_does_not_always_give_it_to_the_same_queue(): void
    {
        // Ten rows per run is a multiple of the five queues, and the source may send one request per run.
        config(['javmeta_queues.feed_pool_limit' => 60, 'javmeta_queues.pacing_horizon_seconds' => 10]);
        $this->source('slow', 10.0);
        foreach ([CrawlQueue::KIND_DETAIL, CrawlQueue::KIND_GALLERY] as $kind) {
            CrawlQueue::factory()->count(20)->create(['source_slug' => 'slow', 'kind' => $kind]);
        }
        $served = [];

        for ($run = 0; $run < 5; $run++) {
            $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
            $served = [...$served, ...array_keys(array_filter($this->claimedByKind()))];
            CrawlQueue::query()->where('status', CrawlQueue::STATUS_CLAIMED)->update(['status' => CrawlQueue::STATUS_DONE]);
            $this->travel(10)->seconds();
        }

        self::assertSame(['detail', 'detail', 'gallery', 'gallery', 'gallery'], $served);
    }

    public function test_every_queue_reports_why_it_stopped(): void
    {
        config(['javmeta_queues.feed_pool_limit' => 60]);
        $this->backlog(CrawlQueue::KIND_LISTING, 1);
        $this->backlog(CrawlQueue::KIND_DETAIL, 20);
        $this->source('slow', 30.0);
        CrawlQueue::factory()->count(5)->create(['source_slug' => 'slow', 'kind' => CrawlQueue::KIND_PERFORMER_DETAIL]);
        $this->backlog(CrawlQueue::KIND_GALLERY, 20);
        $recorded = [];
        $redis = Mockery::mock();
        $redis->shouldReceive('hincrby')->andReturnUsing(static function (string $key, string $field) use (&$recorded): int {
            if (str_starts_with($field, 'q|')) {
                [, $queue, $lane, $reason] = explode('|', $field);
                $recorded[$lane][$queue] = $reason;
            }

            return 1;
        });
        $redis->shouldReceive('pipeline', 'hset', 'expire', 'exec', 'discard')->andReturn(1);
        Redis::shouldReceive('connection')->andReturn($redis);
        $this->app->instance(FeedPoolDiagnostics::class, new FeedPoolDiagnostics());

        $this->artisan('crawler:feed-pool')->assertSuccessful();

        self::assertSame([
            'listing' => 'no_due_rows',
            'detail' => 'global_cap',
            'performer_listing' => 'no_due_rows',
            'performer_detail' => 'exhausted_budget',
            'gallery' => 'global_cap',
        ], $recorded['direct']);
        self::assertSame(['no_due_rows'], array_values(array_unique($recorded['browser'])));
        // Five retry rows per minute leave nothing for this ten-second run.
        self::assertSame(['global_cap'], array_values(array_unique($recorded['retry'])));
    }

    private function backlog(string $kind, int $rows, string $status = CrawlQueue::STATUS_PENDING): void
    {
        // Two sources per kind, so that no source reaches its own budget of 60 requests per minute.
        foreach (['a', 'b'] as $suffix) {
            $this->source($kind . '-' . $suffix, 1.0);
        }
        CrawlQueue::factory()->count($rows)
            ->sequence(['source_slug' => $kind . '-a'], ['source_slug' => $kind . '-b'])
            ->create(['kind' => $kind, 'status' => $status]);
    }

    private function source(string $slug, float $gap): void
    {
        Source::factory()->create([
            'slug' => $slug, 'gap_seconds_default' => $gap, 'gap_seconds_min' => 1, 'gap_seconds_max' => 60, 'gap_seconds_current' => $gap,
        ]);
    }

    /** @return array<string, int> */
    private function claimedByKind(): array
    {
        $claimed = CrawlQueue::query()->where('status', CrawlQueue::STATUS_CLAIMED)->pluck('kind')->countBy();

        return array_map(static fn(string $kind): int => (int) ($claimed[$kind] ?? 0), array_combine(self::KINDS, self::KINDS));
    }
}

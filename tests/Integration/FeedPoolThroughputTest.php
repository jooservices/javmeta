<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\CrawlQueue;
use App\Models\Source;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class FeedPoolThroughputTest extends IntegrationTestCase
{
    private const int PENDING_ROWS = 20_000;

    private const int INTERVAL_SECONDS = 10;

    private const int SOURCES = 40;

    private const int RUNS = 20;

    public function test_twenty_thousand_pending_rows_are_fed_fairly_within_the_interval_and_the_source_limits(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');
        config([
            'javmeta_queues.feed_pool_limit' => 450,
            'javmeta_queues.feed_interval_seconds' => self::INTERVAL_SECONDS,
            'javmeta_queues.per_source_inflight' => 4,
            'javmeta_queues.pacing_horizon_seconds' => 60,
            'javmeta_queues.browser_sources' => [],
        ]);
        foreach (['last-scheduled', 'paid-until', 'runs:direct', 'runs:retry'] as $key) {
            Cache::forget('javmeta:crawl:feed-pool:' . $key);
        }
        $this->seedBacklog();
        Queue::fake();
        $milliseconds = [];
        $dispatched = [];
        $budget = intdiv(60, 5);

        for ($run = 0; $run < self::RUNS; $run++) {
            $before = $this->claimedCount();
            $startedAt = hrtime(true);
            $this->artisan('crawler:feed-pool', ['--scheduled' => true])->assertSuccessful();
            $milliseconds[] = intdiv(hrtime(true) - $startedAt, 1_000_000);
            $dispatched[] = $this->claimedCount() - $before;

            $claimed = DB::table('crawl_queue')->where('status', 'claimed');
            self::assertLessThanOrEqual(4, (int) (clone $claimed)->selectRaw('COUNT(*) AS total')->groupBy('source_slug', 'kind')->orderByDesc('total')->value('total'));
            self::assertLessThanOrEqual($budget, (int) (clone $claimed)->selectRaw('COUNT(*) AS total')->groupBy('source_slug')->orderByDesc('total')->value('total'));
            if ($run === 0) {
                self::assertSame(['detail' => 38, 'gallery' => 37], (clone $claimed)->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->orderBy('kind')->pluck('total', 'kind')->map(static fn(mixed $total): int => (int) $total)->all());
            }

            // The workers finish every row before the next run.
            (clone $claimed)->update(['status' => 'done']);
            $this->travel($run === 9 ? 3600 : self::INTERVAL_SECONDS)->seconds();
        }

        sort($milliseconds);
        $p95 = $milliseconds[(int) ceil(self::RUNS * 0.95) - 1];
        self::assertSame(75, $dispatched[0]);
        self::assertLessThan(self::INTERVAL_SECONDS * 1000, $p95, 'Milliseconds per run: ' . implode(', ', $milliseconds));
    }

    private function seedBacklog(): void
    {
        for ($index = 0; $index < self::SOURCES; $index++) {
            Source::factory()->create([
                'slug' => 'load-' . $index, 'enabled' => true, 'gap_seconds_default' => 5, 'gap_seconds_min' => 1, 'gap_seconds_max' => 60, 'gap_seconds_current' => 5,
            ]);
        }
        DB::insert(
            <<<'SQL'
                INSERT INTO crawl_queue (source_slug, url, kind, status)
                SELECT 'load-' || (n % ?), 'https://load.test/' || n, CASE WHEN n % 3 = 0 THEN 'gallery' ELSE 'detail' END, 'pending'
                FROM generate_series(1, ?) AS n
                SQL,
            [self::SOURCES, self::PENDING_ROWS],
        );
        DB::statement('ANALYZE crawl_queue');
    }

    private function claimedCount(): int
    {
        return CrawlQueue::query()->where('status', CrawlQueue::STATUS_CLAIMED)->count();
    }
}

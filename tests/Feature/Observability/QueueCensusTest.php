<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Console\Commands\Observability\PublishMetricsCommand;
use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieObservation;
use App\Services\Crawl\CrawlQueueCensus;
use App\Services\Crawl\CrawlStatsOperationalSampler;
use App\Services\Crawl\SourceCoverage;
use App\Services\Observability\FleetMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/** The queue and the slow tables are read once per publisher run and give the figures they gave when each was read on its own. */
final class QueueCensusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-02T12:34:00Z'));
        config()->set('javmeta_stats.enabled', true);
    }

    public function test_the_census_gives_the_same_figures_as_one_query_per_figure(): void
    {
        $this->seedQueue();
        $census = new CrawlQueueCensus();

        $byStatus = DB::table('crawl_queue')->selectRaw('status, COUNT(*) AS c')->groupBy('status')->pluck('c', 'status')->map(fn($c): int => (int) $c)->all();
        self::assertEquals($byStatus, $census->byStatus());

        $lanes = [];
        foreach (DB::table('crawl_queue')->selectRaw("COALESCE(claimed_lane, 'unclaimed') AS lane, kind, status, COUNT(*) AS total")->groupBy('lane', 'kind', 'status')->get() as $row) {
            $lanes[$row->lane . '|' . $row->kind . '|' . $row->status] = (int) $row->total;
        }
        $seen = [];
        foreach ($census->byLaneKindStatus() as $row) {
            $seen[$row['lane'] . '|' . $row['kind'] . '|' . $row['status']] = $row['total'];
        }
        self::assertEquals($lanes, $seen);

        $open = DB::table('crawl_queue')->whereIn('status', ['pending', 'retry_pending', 'claimed'])->selectRaw('source_slug, COUNT(*) AS total')->groupBy('source_slug')->pluck('total', 'source_slug')->map(fn($c): int => (int) $c)->all();
        self::assertEquals($open, $census->openBySource());

        self::assertSame(
            ['listing_discovered' => 3, 'listing_crawled' => 1, 'listing_open' => 2, 'detail_pending' => 2, 'detail_done' => 0],
            $census->coverageBySource()['alpha'],
        );
        self::assertSame(['listing_discovered' => 0, 'listing_crawled' => 0, 'listing_open' => 0, 'detail_pending' => 0, 'detail_done' => 1], $census->coverageBySource()['beta']);

        $state = $census->operationalState();
        self::assertSame(['ready' => 2, 'delayed' => 1, 'reserved' => 1], $state);
    }

    public function test_every_queue_figure_of_a_run_costs_one_read_of_the_queue_table(): void
    {
        $this->seedQueue();
        $census = new CrawlQueueCensus();
        $reads = 0;
        $countingReads = 0;
        DB::listen(static function ($query) use (&$reads, &$countingReads): void {
            $reads += str_contains($query->sql, 'group by "source_slug", "kind", "claimed_lane", "status"') ? 1 : 0;
            $countingReads += preg_match('/count\(\*\).*from "crawl_queue"( group by "status"| where "kind" in)/i', $query->sql) === 1 ? 1 : 0;
        });

        app(CrawlStatsOperationalSampler::class)->sample($census);
        $queueMetrics = new ReflectionMethod(PublishMetricsCommand::class, 'queueMetrics');
        $queueMetrics->invoke(app(PublishMetricsCommand::class), $census);
        app(SourceCoverage::class)->report(null, $census);
        (new FleetMetrics())->queue($census);

        self::assertSame(1, $reads);
        self::assertSame(0, $countingReads);
    }

    public function test_the_sampler_stores_the_same_hourly_averages_with_or_without_a_census(): void
    {
        $this->seedQueue();
        app(CrawlStatsOperationalSampler::class)->sample();
        $alone = DB::table('crawl_stats_hourly')->first();
        DB::table('crawl_stats_hourly')->delete();

        app(CrawlStatsOperationalSampler::class)->sample(new CrawlQueueCensus());
        $shared = DB::table('crawl_stats_hourly')->first();

        self::assertEquals(2.0, (float) $alone->queue_ready_avg);
        self::assertEquals([$alone->queue_ready_avg, $alone->queue_delayed_avg, $alone->queue_reserved_avg], [$shared->queue_ready_avg, $shared->queue_delayed_avg, $shared->queue_reserved_avg]);
    }

    public function test_the_conflict_rate_is_read_once_within_its_age_and_gives_the_same_value(): void
    {
        Cache::flush();
        $movie = Movie::factory()->create();
        MovieObservation::factory()->create(['movie_id' => $movie->id, 'field' => 'maker', 'value_hash' => 'a']);
        MovieObservation::factory()->create(['movie_id' => $movie->id, 'field' => 'maker', 'value_hash' => 'b']);
        $other = Movie::factory()->create();
        MovieObservation::factory()->create(['movie_id' => $other->id, 'field' => 'maker', 'value_hash' => 'a']);
        $method = new ReflectionMethod(PublishMetricsCommand::class, 'qualityMetrics');
        $reads = 0;
        DB::listen(static function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'distinct_hashes') ? 1 : 0;
        });

        $first = $this->conflictPoints($method->invoke(app(PublishMetricsCommand::class)));
        $second = $this->conflictPoints($method->invoke(app(PublishMetricsCommand::class)));

        self::assertSame(['maker' => 0.5], $first);
        self::assertSame($first, $second);
        self::assertSame(1, $reads);
    }

    public function test_a_zero_age_reads_the_slow_figures_on_every_run(): void
    {
        config()->set('javmeta_observability.conflict_rate_ttl_seconds', 0);
        $method = new ReflectionMethod(PublishMetricsCommand::class, 'qualityMetrics');
        $reads = 0;
        DB::listen(static function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'distinct_hashes') ? 1 : 0;
        });

        $method->invoke(app(PublishMetricsCommand::class));
        $method->invoke(app(PublishMetricsCommand::class));

        self::assertSame(2, $reads);
    }

    public function test_the_observation_count_of_the_last_day_is_stored_for_its_age_then_read_again(): void
    {
        Cache::flush();
        MovieObservation::factory()->create(['crawled_at' => now()->subHours(2)]);
        MovieObservation::factory()->create(['crawled_at' => now()->subDays(3)]);
        $method = new ReflectionMethod(PublishMetricsCommand::class, 'catalogMetrics');
        $count = static function (array $points): int {
            foreach ($points as $point) {
                if ($point['name'] === 'javmeta_observations_1d') {
                    return $point['value'];
                }
            }

            return -1;
        };

        self::assertSame(1, $count($method->invoke(app(PublishMetricsCommand::class))));
        MovieObservation::factory()->create(['crawled_at' => now()]);
        self::assertSame(1, $count($method->invoke(app(PublishMetricsCommand::class))));
        $this->travel(11)->minutes();
        self::assertSame(2, $count($method->invoke(app(PublishMetricsCommand::class))));
    }

    public function test_the_event_time_is_indexed_for_the_metric_counts(): void
    {
        self::assertTrue(\Illuminate\Support\Facades\Schema::hasIndex('crawl_events', 'crawl_events_created_at_idx'));
    }

    /**
     * @param list<array{name: string, value: float|int, labels?: array<string, string>}> $points
     * @return array<string, float>
     */
    private function conflictPoints(array $points): array
    {
        $rates = [];
        foreach ($points as $point) {
            if ($point['name'] === 'javmeta_observation_conflict_rate') {
                $rates[$point['labels']['field']] = $point['value'];
            }
        }

        return $rates;
    }

    private function seedQueue(): void
    {
        $rows = [
            ['alpha', 'listing', 'done', null, null],
            ['alpha', 'listing', 'pending', null, null],
            ['alpha', 'listing', 'claimed', 'direct', null],
            ['alpha', 'detail', 'pending', null, now()->addMinutes(5)],
            ['alpha', 'detail', 'retry_pending', null, null],
            ['beta', 'detail', 'done', null, null],
            ['beta', 'performer_detail', 'failed', null, null],
            ['beta', 'performer_detail', 'pending', null, now()->subMinute()],
        ];
        foreach ($rows as $i => [$source, $kind, $status, $lane, $next]) {
            CrawlQueue::factory()->create(['source_slug' => $source, 'kind' => $kind, 'status' => $status, 'next_attempt_at' => $next, 'url' => 'https://example.test/' . $i])
                ->forceFill(['claimed_lane' => $lane])->save();
        }
    }
}

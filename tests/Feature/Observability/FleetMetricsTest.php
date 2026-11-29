<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use App\Observability\MetricFamilies;
use App\Services\Observability\FleetMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FleetMetricsTest extends TestCase
{
    use RefreshDatabase;

    /** @param list<array{name: string, value: float|int, labels?: array<string, string>}> $points */
    private static function value(array $points, string $name, array $labels): float|int|null
    {
        foreach ($points as $point) {
            if ($point['name'] === 'javmeta_' . $name && ($point['labels'] ?? []) == $labels) {
                return $point['value'];
            }
        }

        return null;
    }

    private function recordAttempt(string $method, int $ms, ?int $status, ?string $code, string $outcome = 'error'): void
    {
        DB::table('crawl_fetch_attempts')->insert([
            'created_at' => now()->subSeconds(10),
            'source_slug' => 'javbus',
            'crawl_queue_id' => null,
            'url_hash' => str_repeat('a', 64),
            'method' => $method,
            'started_at' => now()->subSeconds(20),
            'duration_ms' => $ms,
            'http_status' => $status,
            'outcome' => $outcome,
            'error_code' => $code,
        ]);
    }

    public function test_fetch_reports_duration_percentiles_and_failure_classes_per_source(): void
    {
        foreach ([100, 200, 300, 400] as $ms) {
            $this->recordAttempt('http', $ms, 200, null, 'ok');
        }
        $this->recordAttempt('http', 50, 403, null);
        $this->recordAttempt('playwright', 900, null, 'challenge');
        $this->recordAttempt('http', 10, null, 'ssrf_blocked');
        $this->recordAttempt('http', 10, null, 'blocked');
        $this->recordAttempt('http', 10, null, 'timeout');
        $this->recordAttempt('http', 5, null, null, 'skipped');

        $points = (new FleetMetrics())->fetch();

        self::assertSame(900, self::value($points, 'fetch_duration_ms', ['source' => 'javbus', 'method' => 'playwright', 'quantile' => 'p50']));
        self::assertSame(50, self::value($points, 'fetch_duration_ms', ['source' => 'javbus', 'method' => 'http', 'quantile' => 'p50']));
        self::assertSame(400, self::value($points, 'fetch_duration_ms', ['source' => 'javbus', 'method' => 'http', 'quantile' => 'p95']));
        self::assertSame(1, self::value($points, 'fetch_failures_1m', ['source' => 'javbus', 'class' => 'http_403']));
        self::assertSame(1, self::value($points, 'fetch_failures_1m', ['source' => 'javbus', 'class' => 'challenge']));
        self::assertSame(1, self::value($points, 'fetch_failures_1m', ['source' => 'javbus', 'class' => 'ssrf']));
        self::assertSame(1, self::value($points, 'fetch_failures_1m', ['source' => 'javbus', 'class' => 'blocked']));
        self::assertNull(self::value($points, 'fetch_failures_1m', ['source' => 'javbus', 'class' => 'timeout']));
    }

    public function test_queue_reports_counts_by_lane_kind_and_oldest_due_age(): void
    {
        CrawlQueue::factory()->create(['kind' => 'detail', 'status' => CrawlQueue::STATUS_PENDING, 'next_attempt_at' => now()->subMinutes(5)]);
        CrawlQueue::factory()->create(['kind' => 'detail', 'status' => CrawlQueue::STATUS_PENDING, 'next_attempt_at' => now()->subMinutes(2)]);
        $busy = CrawlQueue::factory()->create(['kind' => 'listing', 'status' => CrawlQueue::STATUS_CLAIMED, 'started_at' => now()]);
        $busy->forceFill(['claimed_lane' => 'browser'])->save();
        CrawlQueue::factory()->create(['kind' => 'performer_detail', 'status' => CrawlQueue::STATUS_PENDING, 'next_attempt_at' => null]);
        $this->recordAttempt('http', 100, 200, null, 'ok');
        DB::table('crawl_fetch_attempts')->update(['kind' => 'detail', 'crawl_queue_id' => $busy->id]);
        $failed = CrawlQueue::factory()->create(['kind' => 'detail', 'status' => CrawlQueue::STATUS_FAILED]);
        $failed->forceFill(['last_failed_at' => now()->subSeconds(5)])->save();

        $fleet = new FleetMetrics();
        $queue = $fleet->queue();
        $workers = $fleet->workers();

        self::assertSame(2, self::value($queue, 'crawl_queue_by_lane_kind', ['lane' => 'unclaimed', 'kind' => 'detail', 'status' => 'pending']));
        self::assertSame(1, self::value($queue, 'crawl_queue_failed_1m', ['kind' => 'detail']));
        self::assertSame(1, self::value($queue, 'crawl_queue_fetched_1m', ['kind' => 'detail']));
        self::assertSame(0, self::value($queue, 'crawl_queue_oldest_due_age_seconds', ['kind' => 'performer_detail']));
        self::assertEqualsWithDelta(300, self::value($queue, 'crawl_queue_oldest_due_age_seconds', ['kind' => 'detail']), 5);
        self::assertSame(1, self::value($workers, 'crawl_running_by_lane_kind', ['lane' => 'browser', 'kind' => 'listing']));
    }

    public function test_politeness_counts_the_events_of_the_last_minute_per_source_and_kind(): void
    {
        foreach ([['javbus', 'rate_limited'], ['javbus', 'rate_limited'], ['javbus', 'blocked'], ['javbus', 'soft404']] as [$source, $kind]) {
            CrawlEvent::query()->create(['source_slug' => $source, 'kind' => $kind, 'url' => null, 'detail' => [], 'created_at' => now()->subSeconds(5)]);
        }
        CrawlEvent::query()->create(['source_slug' => 'javbus', 'kind' => 'blocked', 'url' => null, 'detail' => [], 'created_at' => now()->subMinutes(10)]);

        $points = (new FleetMetrics())->politeness();

        self::assertSame(2, self::value($points, 'source_throttle_events_1m', ['source' => 'javbus', 'kind' => 'rate_limited']));
        self::assertSame(1, self::value($points, 'source_throttle_events_1m', ['source' => 'javbus', 'kind' => 'blocked']));
        self::assertNull(self::value($points, 'source_throttle_events_1m', ['source' => 'javbus', 'kind' => 'soft404']));
    }

    public function test_host_reports_the_release_marker(): void
    {
        $points = (new FleetMetrics())->host();

        self::assertSame('javmeta_deploy_info', $points[0]['name']);
        self::assertSame(1, $points[0]['value']);
        self::assertSame(PHP_VERSION, $points[0]['labels']['php']);
    }

    public function test_quality_reports_identity_events_and_open_reviews(): void
    {
        $points = (new FleetMetrics())->quality();

        self::assertSame(0, self::value($points, 'performer_identity_reviews_open', []));
    }

    public function test_a_switched_off_family_publishes_nothing(): void
    {
        config()->set('javmeta_observability.families.fetch', false);

        self::assertSame([], MetricFamilies::when('fetch', static fn(): array => [['name' => 'x', 'value' => 1]]));
        self::assertSame([['name' => 'x', 'value' => 1]], MetricFamilies::when('queue', static fn(): array => [['name' => 'x', 'value' => 1]]));
    }
}

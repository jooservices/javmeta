<?php

declare(strict_types=1);

namespace App\Services\Observability;

use App\Models\CrawlQueue;
use App\Observability\MetricStreams;
use App\Repositories\ObservabilityServiceRepository;
use Illuminate\Database\Query\Builder;
use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Schema;

/**
 * Fleet metric streams read from the database for the last minute: fetch duration and failure classes, the queue by
 * lane and kind, work in progress, politeness events, the running release and performer identity activity.
 *
 * @phpstan-type Point array{name: string, value: float|int, labels?: array<string, string>}
 */
final class FleetMetrics
{
    public function __construct(private readonly ?ObservabilityServiceRepository $repository = null) {}

    private function tables(string $table): Builder
    {
        return ($this->repository ?? app(ObservabilityServiceRepository::class))->tableQuery($table);
    }

    /** @return list<Point> */
    public function fetch(): array
    {
        if (! Schema::hasTable('crawl_fetch_attempts')) {
            return [];
        }

        $rows = $this->tables('crawl_fetch_attempts')
            ->where('created_at', '>=', now()->subMinute())
            ->where('outcome', '!=', 'skipped')
            ->get(['source_slug', 'method', 'duration_ms', 'http_status', 'error_code']);

        $durations = [];
        $failures = [];
        foreach ($rows as $row) {
            $durations[(string) $row->source_slug][(string) $row->method][] = (int) $row->duration_ms;
            $class = match (true) {
                $row->error_code === 'ssrf_blocked' => 'ssrf',
                $row->error_code === 'challenge' => 'challenge',
                (int) $row->http_status === 403 => 'http_403',
                $row->error_code === 'blocked' => 'blocked',
                default => null,
            };
            if ($class !== null) {
                $failures[(string) $row->source_slug][$class] = ($failures[(string) $row->source_slug][$class] ?? 0) + 1;
            }
        }

        $points = [];
        foreach ($durations as $source => $methods) {
            foreach ($methods as $method => $samples) {
                sort($samples);
                foreach (['p50' => 0.50, 'p95' => 0.95] as $quantile => $fraction) {
                    $points[] = [
                        'name' => MetricStreams::NAMES['fetch_duration_ms'],
                        'value' => $samples[(int) max(0, ceil($fraction * count($samples)) - 1)],
                        'labels' => ['source' => (string) $source, 'method' => (string) $method, 'quantile' => $quantile],
                    ];
                }
            }
        }
        foreach ($failures as $source => $classes) {
            foreach ($classes as $class => $count) {
                $points[] = [
                    'name' => MetricStreams::NAMES['fetch_failures_1m'],
                    'value' => $count,
                    'labels' => ['source' => (string) $source, 'class' => (string) $class],
                ];
            }
        }

        return $points;
    }

    /** @return list<Point> */
    public function queue(): array
    {
        $points = [];
        $rows = $this->tables('crawl_queue')
            ->selectRaw("COALESCE(claimed_lane, 'unclaimed') AS lane, kind, status, COUNT(*) AS total")
            ->groupBy('lane', 'kind', 'status')
            ->get();
        foreach ($rows as $row) {
            $points[] = [
                'name' => MetricStreams::NAMES['crawl_queue_by_lane_kind'],
                'value' => (int) $row->total,
                'labels' => ['lane' => (string) $row->lane, 'kind' => (string) $row->kind, 'status' => (string) $row->status],
            ];
        }

        $since = now()->subMinute();
        // A finished row keeps no completion time: a successful attempt of the last minute stands for a row done.
        $done = $this->tables('crawl_fetch_attempts')->where('outcome', 'ok')->where('created_at', '>=', $since)
            ->selectRaw('kind, COUNT(DISTINCT crawl_queue_id) AS total')->groupBy('kind')->get();
        $failed = $this->tables('crawl_queue')->where('last_failed_at', '>=', $since)
            ->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->get();
        foreach (['crawl_queue_fetched_1m' => $done, 'crawl_queue_failed_1m' => $failed] as $metric => $rows) {
            foreach ($rows as $row) {
                if ($row->kind !== null) {
                    $points[] = ['name' => MetricStreams::NAMES[$metric], 'value' => (int) $row->total, 'labels' => ['kind' => (string) $row->kind]];
                }
            }
        }

        // A row without a due time is claimable at once, so it counts as due with an age of zero.
        $due = $this->tables('crawl_queue')
            ->whereIn('status', [CrawlQueue::STATUS_PENDING, CrawlQueue::STATUS_RETRY_PENDING])
            ->where(static function (Builder $query): void {
                $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            })
            ->selectRaw('kind, MIN(next_attempt_at) AS oldest')
            ->groupBy('kind')
            ->get();
        foreach ($due as $row) {
            $points[] = [
                'name' => MetricStreams::NAMES['crawl_queue_oldest_due_age_seconds'],
                'value' => $row->oldest === null ? 0 : max(0, (int) CarbonImmutable::parse($row->oldest)->diffInSeconds(now())),
                'labels' => ['kind' => (string) $row->kind],
            ];
        }

        return $points;
    }

    /**
     * Rows being worked on right now per lane and kind: the busy side of worker utilization, to be read against
     * javmeta_horizon_workers (the capacity of each queue and node).
     *
     * @return list<Point>
     */
    public function workers(): array
    {
        $points = [];
        $rows = $this->tables('crawl_queue')
            ->where('status', CrawlQueue::STATUS_CLAIMED)
            ->whereNotNull('started_at')
            ->selectRaw("COALESCE(claimed_lane, 'unknown') AS lane, kind, COUNT(*) AS total")
            ->groupBy('lane', 'kind')
            ->get();
        foreach ($rows as $row) {
            $points[] = [
                'name' => MetricStreams::NAMES['crawl_running_by_lane_kind'],
                'value' => (int) $row->total,
                'labels' => ['lane' => (string) $row->lane, 'kind' => (string) $row->kind],
            ];
        }

        return $points;
    }

    /** @return list<Point> */
    public function politeness(): array
    {
        $points = [];
        $rows = $this->tables('crawl_events')
            ->where('created_at', '>=', now()->subMinute())
            ->whereIn('kind', ['rate_limited', 'blocked', 'challenge', 'proxy_exhausted'])
            ->selectRaw('source_slug, kind, COUNT(*) AS total')
            ->groupBy('source_slug', 'kind')
            ->get();
        foreach ($rows as $row) {
            $points[] = [
                'name' => MetricStreams::NAMES['source_throttle_events_1m'],
                'value' => (int) $row->total,
                'labels' => ['source' => (string) $row->source_slug, 'kind' => (string) $row->kind],
            ];
        }

        return $points;
    }

    /** @return list<Point> */
    public function host(): array
    {
        $version = class_exists(InstalledVersions::class) ? InstalledVersions::getRootPackage()['pretty_version'] : 'unknown';

        return [[
            'name' => MetricStreams::NAMES['deploy_info'],
            'value' => 1,
            'labels' => ['version' => (string) $version, 'php' => PHP_VERSION, 'node' => (string) gethostname()],
        ]];
    }

    /** @return list<Point> */
    public function quality(): array
    {
        $points = [];
        $rows = $this->tables('performer_identity_events')
            ->where('created_at', '>=', now()->subDay())
            ->selectRaw('event_type, COUNT(*) AS total')
            ->groupBy('event_type')
            ->get();
        foreach ($rows as $row) {
            $points[] = [
                'name' => MetricStreams::NAMES['performer_identity_events_1d'],
                'value' => (int) $row->total,
                'labels' => ['event_type' => (string) $row->event_type],
            ];
        }
        $points[] = [
            'name' => MetricStreams::NAMES['performer_identity_reviews_open'],
            'value' => $this->tables('performer_identity_reviews')->where('status', 'open')->count(),
        ];

        return $points;
    }
}

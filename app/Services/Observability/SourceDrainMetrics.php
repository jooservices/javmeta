<?php

declare(strict_types=1);

namespace App\Services\Observability;

use App\Observability\MetricStreams;
use App\Repositories\ObservabilityServiceRepository;
use App\Services\Crawl\CrawlQueueCensus;

/**
 * How fast each source's detail backlog drains.
 *
 * Pending detail rows are the census figure already published as javmeta_crawl_coverage_detail_pending (pending,
 * retry pending and claimed detail rows). This class does not read the queue again for that figure and does not
 * publish a second series. Completions and rate-limited attempts are counts over the last hour of
 * crawl_fetch_attempts. That window is the indexed created_at column, so the points are read on every run and are
 * not stored.
 *
 * @phpstan-type Point array{name: string, value: float|int, labels: array{source: string}}
 */
final class SourceDrainMetrics
{
    public function __construct(private readonly ?ObservabilityServiceRepository $repository = null) {}

    /** @return list<Point> */
    public function points(CrawlQueueCensus $census): array
    {
        $since = now()->subHour();
        $completed = $this->repository()->detailRowsCompletedSince($since);
        $limited = $this->repository()->rateLimitedAttemptsSince($since);
        $pending = [];
        foreach ($census->coverageBySource() as $source => $figures) {
            $pending[$source] = $figures['detail_pending'];
        }

        $points = [];
        foreach ($completed as $source => $total) {
            $points[] = $this->point('source_detail_done_1h', $total, $source);
            $points[] = $this->point('source_detail_hours_to_drain', ($pending[$source] ?? 0) / $total, $source);
        }
        foreach ($limited as $source => $total) {
            $points[] = $this->point('source_rate_limited_attempts_1h', $total, $source);
        }

        return $points;
    }

    /** @return Point */
    private function point(string $name, float|int $value, string $source): array
    {
        return [
            'name' => MetricStreams::NAMES[$name],
            'value' => $value,
            'labels' => ['source' => $source],
        ];
    }

    private function repository(): ObservabilityServiceRepository
    {
        return $this->repository ?? app(ObservabilityServiceRepository::class);
    }
}

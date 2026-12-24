<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Repositories\CatalogCoverageRepository;
use App\Repositories\SourceRepository;
use App\Services\Persist\CompletenessTierCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * How much of each source's catalogue is collected, and how many unique movies that makes. The daily refresh() counts and stores
 * the result; every reader takes the stored one. A figure that cannot be measured is null (unknown), and the only estimates are
 * named so: the sampled overlap and expected_unique_estimate.
 *
 * @phpstan-type SourceRow array{source: string, catalog_size: int|null, size_origin: string, size_measured_at: string|null, discovered: int, stored: int, enriched: int, percent_complete: float|null, stored_per_day: float|null, days_to_complete: int|null, sampled: int, only_here: float|null, shared_with: array<string, float>}
 * @phpstan-type Snapshot array{generated_at: string, unique_movies: int, source_records: int, expected_unique_estimate: int|null, sources_without_size: int, sources: list<SourceRow>}
 */
final class CatalogCoverage
{
    public const SITE_COUNT = 'site_count';

    public const UNKNOWN = 'unknown';

    private const RESULT_KEY = 'javmeta:catalog-coverage:result';

    private const HISTORY_KEY = 'javmeta:catalog-coverage:history';

    private const SAMPLE_SIZE = 10000;

    /** Days of daily counts the crawl rate is taken over. */
    private const RATE_DAYS = 7;

    public function __construct(
        private readonly CatalogCoverageRepository $counts,
        private readonly SourceRepository $sources,
        private readonly SourceCatalogSize $sizes,
        private readonly SourceOverlap $overlap,
    ) {}

    /** @return Snapshot|null */
    public function stored(): ?array
    {
        /** @var Snapshot|null $snapshot */
        $snapshot = Cache::get(self::RESULT_KEY);

        return $snapshot;
    }

    /** @return Snapshot */
    public function refresh(): array
    {
        $unique = $this->counts->uniqueMovies();
        $records = $this->counts->recordsBySource(CompletenessTierCalculator::MAX_TIER);
        $discovered = $this->counts->discoveredBySource();
        $overlap = $this->overlap->estimate($this->counts->sampleSourcesByMovie(self::SAMPLE_SIZE));
        $sizes = $this->sizes->stored();
        $rates = $this->storedPerDay(array_map(static fn(array $record): int => $record['stored'], $records));

        $rows = [];
        foreach ($this->sources->enabledSlugs() as $slug) {
            $stored = $records[$slug]['stored'] ?? 0;
            $size = $sizes[$slug]['total'] ?? null;
            $rows[] = [
                'source' => $slug,
                'catalog_size' => $size,
                'size_origin' => $size === null ? self::UNKNOWN : self::SITE_COUNT,
                'size_measured_at' => $sizes[$slug]['measured_at'] ?? null,
                'discovered' => $discovered[$slug] ?? 0,
                'stored' => $stored,
                'enriched' => $records[$slug]['enriched'] ?? 0,
                'percent_complete' => $size === null ? null : round($stored / $size * 100, 1),
                'stored_per_day' => $rates[$slug] ?? null,
                'days_to_complete' => $size === null ? null : $this->daysLeft($size - $stored, $rates[$slug] ?? null),
                ...($overlap[$slug] ?? ['sampled' => 0, 'only_here' => null, 'shared_with' => []]),
            ];
        }

        $snapshot = [
            'generated_at' => CarbonImmutable::now()->toIso8601String(),
            'unique_movies' => $unique,
            'source_records' => array_sum(array_column($records, 'stored')),
            'expected_unique_estimate' => $this->expectedUnique($unique, $rows),
            'sources_without_size' => count(array_filter($rows, static fn(array $row): bool => $row['catalog_size'] === null)),
            'sources' => $rows,
        ];
        Cache::forever(self::RESULT_KEY, $snapshot);

        return $snapshot;
    }

    /**
     * Unique movies once every source of known size is complete: what is stored now plus, per source, the missing records times
     * the sampled share of its movies no other source has. Null when no source has both figures.
     *
     * @param list<SourceRow> $rows
     */
    private function expectedUnique(int $unique, array $rows): ?int
    {
        $known = array_filter($rows, static fn(array $row): bool => $row['catalog_size'] !== null && $row['only_here'] !== null);
        if ($known === []) {
            return null;
        }
        $new = array_map(static fn(array $row): float => max(0, $row['catalog_size'] - $row['stored']) * $row['only_here'], $known);

        return $unique + (int) round(array_sum($new));
    }

    private function daysLeft(int $missing, ?float $perDay): ?int
    {
        if ($missing <= 0) {
            return 0;
        }

        return $perDay !== null && $perDay > 0 ? (int) ceil($missing / $perDay) : null;
    }

    /**
     * Records gained per day since the oldest count of the last RATE_DAYS days; empty until that count is a day old.
     *
     * @param array<string, int> $stored
     * @return array<string, float>
     */
    private function storedPerDay(array $stored): array
    {
        $now = CarbonImmutable::now();
        /** @var array<string, array{at: int, stored: array<string, int>}> $history */
        $history = array_filter(
            (array) Cache::get(self::HISTORY_KEY, []),
            static fn(string $date): bool => $date >= $now->subDays(self::RATE_DAYS)->toDateString(),
            ARRAY_FILTER_USE_KEY,
        );
        $history[$now->toDateString()] ??= ['at' => $now->getTimestamp(), 'stored' => $stored];
        ksort($history);
        Cache::forever(self::HISTORY_KEY, $history);

        $oldest = reset($history);
        $days = ($now->getTimestamp() - $oldest['at']) / 86400;
        // The daily run may start a little earlier than the day before.
        if ($days < 0.9) {
            return [];
        }

        $rates = [];
        foreach ($stored as $slug => $count) {
            $rates[$slug] = round(($count - ($oldest['stored'][$slug] ?? 0)) / $days, 2);
        }

        return $rates;
    }
}

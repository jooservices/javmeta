<?php

declare(strict_types=1);

namespace App\Console\Commands\Crawler;

use App\Services\Crawl\CatalogCoverage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class CatalogCoverageCommand extends Command
{
    private const UNKNOWN = 'unknown';

    protected $signature = 'crawler:catalog-coverage {--refresh : Count again and store the result; reads whole tables, so it is scheduled once a day}';

    protected $description = 'Per enabled source: catalogue size, found, stored, full data, percent complete, days left and overlap; and the unique movies of all sources. Shows the stored daily result.';

    public function handle(CatalogCoverage $coverage): int
    {
        $result = $this->option('refresh') ? $coverage->refresh() : $coverage->stored();
        if ($result === null) {
            $this->error('No result is stored yet; the daily run writes it (crawler:catalog-coverage --refresh).');

            return self::FAILURE;
        }

        $this->table(
            ['Source', 'Catalogue size', 'Size from', 'Found', 'Stored', 'Full data', 'Complete', 'Days left', 'Only here (sample)', 'Shared most with (sample)'],
            array_map(fn(array $row): array => [
                $row['source'],
                $this->number($row['catalog_size']),
                $row['size_measured_at'] === null ? self::UNKNOWN : 'site count, ' . CarbonImmutable::parse($row['size_measured_at'])->toDateString(),
                $this->number($row['discovered']),
                $this->number($row['stored']),
                $this->number($row['enriched']),
                $row['percent_complete'] === null ? self::UNKNOWN : sprintf('%.1f%%', $row['percent_complete']),
                $this->number($row['days_to_complete']),
                $row['only_here'] === null ? self::UNKNOWN : sprintf('%d%% of %d', round($row['only_here'] * 100), $row['sampled']),
                $this->shared($row['shared_with']),
            ], $result['sources']),
        );
        $this->line('Counted at: ' . $result['generated_at']);
        $this->line('Unique movies: ' . $this->number($result['unique_movies']));
        $this->line('Source records: ' . $this->number($result['source_records']));
        $this->line(sprintf('Expected unique movies (estimate; %d sources of unknown size add nothing): %s', $result['sources_without_size'], $this->number($result['expected_unique_estimate'])));

        return self::SUCCESS;
    }

    private function number(?int $value): string
    {
        return $value === null ? self::UNKNOWN : number_format($value);
    }

    /** @param array<string, float> $shares */
    private function shared(array $shares): string
    {
        $top = array_slice($shares, 0, 3, true);

        return $top === [] ? '-' : implode(', ', array_map(static fn(string $slug, float $share): string => sprintf('%s %d%%', $slug, round($share * 100)), array_map('strval', array_keys($top)), $top));
    }
}

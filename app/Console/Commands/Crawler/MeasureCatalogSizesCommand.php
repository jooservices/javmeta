<?php

declare(strict_types=1);

namespace App\Console\Commands\Crawler;

use App\Repositories\SourceRepository;
use App\Services\Crawl\SourceCatalogSize;
use Illuminate\Console\Command;

final class MeasureCatalogSizesCommand extends Command
{
    protected $signature = 'crawler:measure-catalog-sizes {--source= : Only this source} {--delay=5 : Seconds between two sources}';

    protected $description = 'Read the total each source states on its own listing (one request per source) and keep it for crawler:catalog-coverage.';

    public function handle(SourceCatalogSize $sizes, SourceRepository $sources): int
    {
        $requested = $this->option('source');
        $slugs = array_values(array_filter(
            $sources->enabledSlugs(),
            static fn(string $slug): bool => ($requested === null || $requested === $slug)
                && $sizes->measurable($slug)
                && $sources->findSource($slug)?->circuit_state !== 'open',
        ));
        if ($slugs === []) {
            $this->error('No enabled source to measure.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($slugs as $index => $slug) {
            if ($index > 0) {
                sleep(max(0, (int) $this->option('delay')));
            }
            $result = $sizes->measure($slug);
            $rows[] = [$slug, $result['status'], $result['total'] ?? 'unknown', (string) $result['reason']];
        }
        $this->table(['Source', 'Result', 'Stated total', 'Reason'], $rows);

        return self::SUCCESS;
    }
}

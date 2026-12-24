<?php

declare(strict_types=1);

namespace App\Console\Commands\Crawler;

use App\Models\Performer;
use App\Repositories\CrawlQueueRepository;
use App\Services\Crawl\PerformerMovieDiscovery;
use Illuminate\Console\Command;

/**
 * Performers crawled before their source discovered movies from performer pages are never fetched again, so their movies would
 * stay unknown. This reads the profiles already stored: it makes no request, and running it again changes nothing.
 */
final class DiscoverPerformerMoviesCommand extends Command
{
    protected $signature = 'crawler:discover-performer-movies {--source= : Only this source}';

    protected $description = 'Store or queue the movies of the performers that are already in the catalog, without a request.';

    public function handle(PerformerMovieDiscovery $discovery): int
    {
        $requested = $this->option('source');
        $slugs = is_string($requested) && $requested !== '' ? [$requested] : array_map(strval(...), array_keys((array) config('javmeta_sources.sources')));
        $supported = array_values(array_filter($slugs, $discovery->supports(...)));
        if ($supported === []) {
            $this->error('Source [' . implode(', ', $slugs) . '] does not discover movies from performer pages.');

            return self::FAILURE;
        }

        foreach ($supported as $slug) {
            [$performers, $cards, $new] = $this->discoverSource($discovery, $slug);
            $this->line("{$slug}: {$performers} performers, {$cards} movie cards, {$new} new movies");
        }

        return self::SUCCESS;
    }

    /** @return array{int, int, int} performers read, cards read, movies new for the source */
    private function discoverSource(PerformerMovieDiscovery $discovery, string $slug): array
    {
        $totals = [0, 0, 0];
        $performers = app(CrawlQueueRepository::class)->modelQuery(Performer::class)
            ->select(['id', 'external_id', 'attrs'])
            ->where('source_slug', $slug)
            ->lazyById(200);
        foreach ($performers as $performer) {
            $found = $discovery->discover($slug, (string) $performer->getAttribute('external_id'), (array) data_get($performer->getAttribute('attrs'), 'extra', []));
            $totals[0]++;
            $totals[1] += $found['cards'] ?? 0;
            $totals[2] += $found['new'] ?? 0;
        }

        return $totals;
    }
}

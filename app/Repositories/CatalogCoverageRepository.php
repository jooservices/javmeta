<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\CrawlQueue;
use Illuminate\Support\Facades\DB;

/**
 * Counts behind the catalogue coverage. recordsBySource and discoveredBySource read a whole big table once, so only the daily
 * refresh may call them, never a request or a frequent task.
 */
final class CatalogCoverageRepository
{
    private const CHUNK = 1000;

    /** Movies are unique by canonical code (movies.code_normalized). */
    public function uniqueMovies(): int
    {
        return DB::table('movies')->count();
    }

    /** @return array<string, array{stored: int, enriched: int}> records of each source, and how many belong to a movie of the given completeness tier */
    public function recordsBySource(int $fullTier): array
    {
        $rows = DB::table('movie_sources')
            ->join('movies', 'movies.id', '=', 'movie_sources.movie_id')
            ->selectRaw('movie_sources.site_slug, COUNT(*) AS stored, SUM(CASE WHEN movies.completeness_tier >= ? THEN 1 ELSE 0 END) AS enriched', [$fullTier])
            ->groupBy('movie_sources.site_slug')
            ->get();
        $records = [];
        foreach ($rows as $row) {
            $records[(string) $row->site_slug] = ['stored' => (int) $row->stored, 'enriched' => (int) $row->enriched];
        }

        return $records;
    }

    /** @return array<string, int> detail pages of each source in the queue, in every status */
    public function discoveredBySource(): array
    {
        return DB::table('crawl_queue')
            ->where('kind', CrawlQueue::KIND_DETAIL)
            ->selectRaw('source_slug, COUNT(*) AS total')
            ->groupBy('source_slug')
            ->pluck('total', 'source_slug')
            ->map(static fn(mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * The sources of at most $size movies picked at random over the id range (index lookups only). Ids that no longer exist
     * make the sample smaller, not skewed.
     *
     * @return array<int, list<string>>
     */
    public function sampleSourcesByMovie(int $size): array
    {
        $first = (int) DB::table('movies')->min('id');
        $last = (int) DB::table('movies')->max('id');
        $sample = [];
        foreach (array_chunk($this->randomIds($first, $last, $size), self::CHUNK) as $ids) {
            foreach (DB::table('movie_sources')->whereIn('movie_id', $ids)->get(['movie_id', 'site_slug']) as $row) {
                $sample[(int) $row->movie_id][] = (string) $row->site_slug;
            }
        }

        return $sample;
    }

    /** @return list<int> */
    private function randomIds(int $first, int $last, int $size): array
    {
        if ($last - $first < $size) {
            return range($first, $last);
        }
        $ids = [];
        for ($pick = 0; $pick < $size; $pick++) {
            $ids[random_int($first, $last)] = true;
        }

        return array_keys($ids);
    }
}

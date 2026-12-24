<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Repositories\CrawlStatsServiceRepository;
use App\Repositories\SourceRepository;
use Carbon\CarbonImmutable;

/**
 * Per-source coverage: how many listing pages were found and crawled, how many detail rows are pending and done, and how long ago
 * the source last stored a new movie, how many days the open rows take at the current speed, and a verdict on whether those
 * figures prove the source exhausted.
 *
 * The figures come from the queue and the catalog (the first sighting of each movie); nothing new is stored.
 */
final class SourceCoverage
{
    public const EXHAUSTED = 'exhausted';

    public const NOT_FULLY_CRAWLED = 'not_fully_crawled';

    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly CrawlStatsServiceRepository $stats,
        private readonly SourceRepository $sources,
    ) {}

    /**
     * @return list<array{source_slug: string, listing_discovered: int, listing_crawled: int, detail_pending: int, detail_done: int, rows_open: int, pages_per_day: int, days_to_complete: float|null, last_new_item_age_seconds: int|null, verdict: string}>
     */
    public function report(?string $source = null, ?CrawlQueueCensus $census = null): array
    {
        $now = CarbonImmutable::now();
        $census ??= new CrawlQueueCensus($this->stats);
        $counts = $census->coverageBySource();
        $lastNew = $this->stats->lastNewItemBySource($now->subDays($this->days()));
        $open = $census->openBySource();
        $read = $this->stats->pagesReadBySource($now->subDay());
        $rows = [];
        foreach ($this->sources->enabledSlugs() as $slug) {
            if ($source !== null && $source !== $slug) {
                continue;
            }
            $figures = $counts[$slug] ?? ['listing_discovered' => 0, 'listing_crawled' => 0, 'listing_open' => 0, 'detail_pending' => 0, 'detail_done' => 0];
            $age = isset($lastNew[$slug]) ? max(0, $now->getTimestamp() - $lastNew[$slug]->getTimestamp()) : null;
            $rows[] = [
                'source_slug' => $slug,
                'listing_discovered' => $figures['listing_discovered'],
                'listing_crawled' => $figures['listing_crawled'],
                'detail_pending' => $figures['detail_pending'],
                'detail_done' => $figures['detail_done'],
                'rows_open' => $open[$slug] ?? 0,
                'pages_per_day' => $read[$slug] ?? 0,
                'days_to_complete' => $this->daysToComplete($open[$slug] ?? 0, $read[$slug] ?? 0),
                'last_new_item_age_seconds' => $age,
                'verdict' => $this->verdict($figures, $age),
            ];
        }

        return $rows;
    }

    /**
     * The days the open rows take at the speed of the last 24 hours. All kinds count because they share the request gap of the
     * source. It covers the pages found so far, so it is a lower bound while lists still lead to new pages. Null: there is open
     * work and nothing was read in those hours, so no speed is known.
     */
    private function daysToComplete(int $open, int $pagesPerDay): ?float
    {
        return match (true) {
            $open === 0 => 0.0,
            $pagesPerDay === 0 => null,
            default => $open / $pagesPerDay,
        };
    }

    /**
     * Not fully crawled: something is still open, or the source stored a new movie within the configured days. Exhausted: nothing
     * is open, at least one listing page was crawled and the source stored no new movie in those days. Without a crawled
     * listing page the figures prove nothing.
     *
     * @param array{listing_discovered: int, listing_crawled: int, listing_open: int, detail_pending: int, detail_done: int} $figures
     */
    private function verdict(array $figures, ?int $ageSeconds): string
    {
        if ($figures['listing_open'] > 0 || $figures['detail_pending'] > 0 || $ageSeconds !== null) {
            return self::NOT_FULLY_CRAWLED;
        }

        return $figures['listing_crawled'] > 0 ? self::EXHAUSTED : self::UNKNOWN;
    }

    /** The days without a new movie after which a source with nothing pending counts as exhausted. */
    public function days(): int
    {
        return max(1, (int) config('javmeta_queues.coverage_exhausted_after_days', 7));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Models\CrawlQueue;
use App\Repositories\CrawlStatsServiceRepository;
use Carbon\CarbonImmutable;

/**
 * The crawl queue counted once. One grouped read of the table holds every queue figure the metric publisher needs (depth per
 * status, per lane and kind, coverage per source, open rows per source, ready, delayed and reserved rows), so one publisher run
 * reads the million-row table once instead of once per figure. The rows are kept for the life of the instance: make a new
 * instance for a new reading.
 */
final class CrawlQueueCensus
{
    /** @var list<object>|null */
    private ?array $rows = null;

    public function __construct(
        private readonly ?CrawlStatsServiceRepository $repository = null,
        private readonly ?CarbonImmutable $now = null,
    ) {}

    /** @return array<string, int> rows per status */
    public function byStatus(): array
    {
        $counts = [];
        foreach ($this->rows() as $row) {
            $counts[(string) $row->status] = ($counts[(string) $row->status] ?? 0) + (int) $row->total;
        }

        return $counts;
    }

    /** @return list<array{lane: string, kind: string, status: string, total: int}> a row without a claimed lane reads as unclaimed */
    public function byLaneKindStatus(): array
    {
        $groups = [];
        foreach ($this->rows() as $row) {
            $lane = (string) ($row->claimed_lane ?? 'unclaimed');
            $key = $lane . "\0" . $row->kind . "\0" . $row->status;
            $groups[$key] ??= ['lane' => $lane, 'kind' => (string) $row->kind, 'status' => (string) $row->status, 'total' => 0];
            $groups[$key]['total'] += (int) $row->total;
        }

        return array_values($groups);
    }

    /** @return array<string, int> open rows (pending, retry pending or claimed) of every kind per source */
    public function openBySource(): array
    {
        $open = [];
        foreach ($this->rows() as $row) {
            if (in_array($row->status, self::OPEN, true)) {
                $open[(string) $row->source_slug] = ($open[(string) $row->source_slug] ?? 0) + (int) $row->total;
            }
        }

        return $open;
    }

    /**
     * Listing pages and detail rows of every source.
     *
     * @return array<string, array{listing_discovered: int, listing_crawled: int, listing_open: int, detail_pending: int, detail_done: int}>
     */
    public function coverageBySource(): array
    {
        $counts = [];
        foreach ($this->rows() as $row) {
            if (! in_array($row->kind, [CrawlQueue::KIND_LISTING, CrawlQueue::KIND_DETAIL], true)) {
                continue;
            }
            $source = (string) $row->source_slug;
            $counts[$source] ??= ['listing_discovered' => 0, 'listing_crawled' => 0, 'listing_open' => 0, 'detail_pending' => 0, 'detail_done' => 0];
            $total = (int) $row->total;
            $open = in_array($row->status, self::OPEN, true) ? $total : 0;
            $done = $row->status === CrawlQueue::STATUS_DONE ? $total : 0;
            if ($row->kind === CrawlQueue::KIND_LISTING) {
                $counts[$source]['listing_discovered'] += $total;
                $counts[$source]['listing_crawled'] += $done;
                $counts[$source]['listing_open'] += $open;
            } else {
                $counts[$source]['detail_pending'] += $open;
                $counts[$source]['detail_done'] += $done;
            }
        }

        return $counts;
    }

    /** @return array{ready: int, delayed: int, reserved: int} */
    public function operationalState(): array
    {
        $state = ['ready' => 0, 'delayed' => 0, 'reserved' => 0];
        foreach ($this->rows() as $row) {
            $state['ready'] += (int) ($row->ready ?? 0);
            $state['delayed'] += (int) ($row->delayed ?? 0);
            $state['reserved'] += $row->status === CrawlQueue::STATUS_CLAIMED ? (int) $row->total : 0;
        }

        return $state;
    }

    private const OPEN = [CrawlQueue::STATUS_PENDING, CrawlQueue::STATUS_RETRY_PENDING, CrawlQueue::STATUS_CLAIMED];

    /** @return list<object> */
    private function rows(): array
    {
        return $this->rows ??= ($this->repository ?? app(CrawlStatsServiceRepository::class))
            ->queueCensusRows($this->now ?? CarbonImmutable::now()->utc());
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Models\CrawlQueue;
use App\Repositories\CrawlQueueRepository;
use JOOservices\CrawlerX\Dto\CrawlItemResultDto;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;

/**
 * Queues what a listing page shows and decides whether the page behind it is worth reading.
 *
 * A shallow pass ends after a few known pages. A deep pass ends only at the last page or once the site provably repeats itself.
 *
 * @phpstan-import-type Chain from ListingPassState
 */
final class ListingPageRecorder
{
    public const ENDED_KNOWN = 'known_pages';

    public const ENDED_REPEATING = 'repeating_pages';

    private const LISTING_KINDS = [CrawlQueue::KIND_LISTING, CrawlQueue::KIND_PERFORMER_LISTING];

    public function __construct(
        private readonly CrawlQueueService $queue,
        private readonly CrawlQueueRepository $repository,
        private readonly ListingPassState $state,
    ) {}

    /** @return array{items: int, enqueued: int, new_items: int, pass: string, skipped_codeless?: int, ended?: string} the detail of the crawl event */
    public function record(CrawlQueue $row, CrawlListResultDto $list, ?int $terminalNewItems = null): array
    {
        $source = (string) $row->source_slug;
        $kind = (string) $row->kind;
        $chain = $this->state->chain($source, (string) $row->url);
        [$urls, $items, $newItems, $newListings, $skipped] = $this->enqueueItems($source, $list, $chain['deep'], $terminalNewItems);

        $chain = $this->advance($chain, $urls, $items, $newItems, $newListings + $skipped, $items === 0 && $skipped > 0);
        $ended = $list->pagination->nextUrl === null ? null : $this->endReason($chain, $source, $kind);
        if ($list->pagination->nextUrl !== null && $ended === null) {
            $this->enqueueNextPage($list->pagination->nextUrl, $source, $kind, $chain, $newItems);
        }

        if ($chain['deep']) {
            $this->state->touchDeepPass($source, $kind);
        }
        $this->state->recordRead($source, (string) $row->url, $chain['deep']);
        $this->state->recordPage($source, $kind, $newItems > 0);
        $this->state->forgetPageRetries((int) $row->id);
        $this->state->forgetChain($source, (string) $row->url);

        $detail = [
            'items' => count($list->items),
            'enqueued' => count($list->items),
            'new_items' => $newItems,
            'pass' => $chain['deep'] ? 'deep' : 'shallow',
        ];

        if ($this->skipsCodeless($source)) {
            $detail['skipped_codeless'] = $skipped;
        }

        return $ended === null ? $detail : $detail + ['ended' => $ended];
    }

    /**
     * Only movies, performers and galleries count as items: rows of nested listings are deleted and queued again by every pass.
     *
     * A source that sets `skip_codeless_items` gets no detail row for an item without a product code. Such an item is neither new nor
     * known: it is not counted as an item, and it is passed on in the nested-listing count so that a page showing nothing else is not
     * mistaken for a page that repeats the site.
     *
     * @return array{0: list<string>, 1: int, 2: int, 3: int, 4: int} the distinct URLs of the page, how many are items, how many items were unknown, how many nested listings this pass had not queued, and how many codeless items were skipped
     */
    private function enqueueItems(string $source, CrawlListResultDto $list, bool $deep, ?int $terminalNewItems): array
    {
        $urls = [];
        $items = [];
        $new = 0;
        $newListings = 0;
        $skipped = 0;
        $skipCodeless = $this->skipsCodeless($source);
        $terminal = config("javmeta_sources.sources.{$source}.listing_items_terminal") === true;
        foreach ($list->items as $item) {
            $kind = CrawlQueue::kindForNextCrawlType($item->nextCrawlType, $list->entityType);
            $urls[$item->url] = $item->url;
            if ($skipCodeless && $kind === CrawlQueue::KIND_DETAIL && $this->movieCode($item) === '') {
                $skipped++;

                continue;
            }
            if ($terminal && $kind === CrawlQueue::KIND_DETAIL) {
                $items[$item->url] = true;

                continue;
            }
            $created = $this->queue->enqueue($item->url, $source, $kind)->wasRecentlyCreated;
            if (in_array($kind, self::LISTING_KINDS, true)) {
                $newListings += $created ? 1 : 0;
                if ($created && $deep) {
                    $this->state->startDeep($source, $item->url);
                } elseif ($created) {
                    $this->state->startShallow($source, $item->url);
                }

                continue;
            }
            $items[$item->url] = true;
            $new += $created ? 1 : 0;
        }

        return [array_values($urls), count($items), $terminalNewItems ?? $new, $newListings, $skipped];
    }

    private function skipsCodeless(string $source): bool
    {
        return config("javmeta_sources.sources.{$source}.skip_codeless_items") === true;
    }

    private function movieCode(CrawlItemResultDto $item): string
    {
        $movie = $item->meta['movie'] ?? null;
        $code = is_array($movie) ? ($movie['code'] ?? null) : null;

        return is_string($code) ? trim($code) : '';
    }

    /**
     * A page repeats the site when it shows the same URLs as the page before it, or only nested listings this pass has queued already.
     *
     * @param Chain $chain
     * @param list<string> $urls
     * @param bool $skippedOnly the page showed nothing but skipped codeless cards: it is progress through the listing, not a known page
     * @return Chain
     */
    private function advance(array $chain, array $urls, int $items, int $newItems, int $newListings, bool $skippedOnly = false): array
    {
        sort($urls);
        $print = hash('sha256', implode("\n", $urls));
        $onlyQueuedListings = $urls !== [] && $items === 0 && $newListings === 0;
        $repeats = $newItems === 0 && ($onlyQueuedListings || $print === $chain['print']) ? $chain['repeats'] + 1 : 0;

        $progress = $newItems > 0 || $skippedOnly;

        return [
            'deep' => $chain['deep'],
            'pages' => $progress ? 0 : $chain['pages'] + 1,
            'items' => $progress ? 0 : $chain['items'] + $items,
            'known' => $progress ? 0 : $chain['known'],
            'print' => $print,
            'repeats' => $repeats,
        ];
    }

    /** @param Chain $chain */
    private function endReason(array &$chain, string $source, string $kind): ?string
    {
        if (! $chain['deep']) {
            return $chain['pages'] >= $this->limit('known_pages_limit', 3) ? self::ENDED_KNOWN : null;
        }

        // Terminal cards have no detail queue rows to count. A deep pass must follow the listing's pagination to its end.
        if (config("javmeta_sources.sources.{$source}.listing_items_terminal") === true) {
            return null;
        }

        $limit = $this->limit('repeated_pages_limit', 50);
        if ($chain['pages'] < $limit) {
            return null;
        }

        return $chain['repeats'] >= $limit || $this->readMoreThanIsKnown($chain, $source, $kind, $limit) ? self::ENDED_REPEATING : null;
    }

    /**
     * Every known item can appear only once in a listing that makes progress. When the pages without a new item showed more items
     * than the source has, the site is repeating itself. Until then the known pages may be the part an interrupted pass had
     * already read, with unread pages behind them. `$limit` more pages allow for items that move between pages meanwhile.
     *
     * @param Chain $chain
     */
    private function readMoreThanIsKnown(array &$chain, string $source, string $kind, int $limit): bool
    {
        $perPage = $chain['items'] / $chain['pages'];
        $allowance = (int) ceil($perPage * $limit);
        if ($chain['items'] <= $chain['known'] + $allowance) {
            return false;
        }

        // Counting is the expensive part, so it is repeated only when the last count has been used up.
        $chain['known'] = $this->repository->countItems($source, $this->itemKinds($kind));

        return $chain['items'] > $chain['known'] + $allowance;
    }

    /** @return list<string> */
    private function itemKinds(string $listingKind): array
    {
        return $listingKind === CrawlQueue::KIND_PERFORMER_LISTING
            ? [CrawlQueue::KIND_PERFORMER_DETAIL]
            : [CrawlQueue::KIND_DETAIL, CrawlQueue::KIND_GALLERY];
    }

    /** @param Chain $chain */
    private function enqueueNextPage(string $url, string $source, string $kind, array $chain, int $newItems): void
    {
        $next = $this->queue->enqueue($url, $source, $kind);
        if ($next->wasRecentlyCreated) {
            $this->state->handOver($source, $url, $chain);

            return;
        }

        if ($next->status === CrawlQueue::STATUS_DONE) {
            // New items push older ones onto a page this loop has read already. A deep pass goes on through the pages a shallow one
            // has read; its own reading clears that mark, so it opens a page once and cannot run in a circle.
            $readAgain = $chain['deep'] ? $this->state->wasReadShallow($source, $url) : $newItems > 0;
            if ($readAgain && $this->queue->reopenListingPage($next)) {
                $this->state->handOver($source, $url, $chain);
            }

            return;
        }

        if ($chain['deep']) {
            // The waiting or failed page carries the deep pass on, and a page that was given up gets its retries back.
            $this->state->handOver($source, $url, $chain);
            $this->state->forgetPageRetries((int) $next->id);
        }
    }

    private function limit(string $key, int $default): int
    {
        return max(1, (int) config('javmeta_sources.defaults.loop.' . $key, $default));
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Repositories\CrawlQueueRepository;
use App\Enums\CrawlErrorCode;
use App\Jobs\Concerns\HandlesCrawlQueueRow;
use App\Jobs\Middleware\TraceCrawlJob;
use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use App\Models\Source;
use App\Services\Crawl\FetchAttemptRecorder;
use App\Services\Crawl\ListedMovieStore;
use App\Services\Crawl\ListingPageRecorder;
use App\Services\Crawl\SourceActivityRecorder;
use App\Services\Crawl\SourceThrottle;
use App\Services\Crawler\CrawlerxClient;
use App\Support\Crawl\LaravelCrawlQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;

final class FetchListingJob implements ShouldQueue
{
    use Dispatchable;
    use HandlesCrawlQueueRow;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $crawlQueueId,
        public readonly ?string $traceparent = null,
        public readonly ?string $claimToken = null,
    ) {
        $this->onQueue(LaravelCrawlQueue::forListing());
    }

    /** @return list<class-string> */
    public function middleware(): array
    {
        return [TraceCrawlJob::class];
    }

    public function handle(CrawlerxClient $client, SourceActivityRecorder $activity, SourceThrottle $throttle): void
    {
        $row = $this->queueRow($this->crawlQueueId, CrawlQueue::KIND_LISTING);
        if (! $row instanceof CrawlQueue || $row->kind !== CrawlQueue::KIND_LISTING) {
            return;
        }

        $source = app(CrawlQueueRepository::class)->modelQuery(Source::class)->find($row->source_slug);
        if (! $source instanceof Source) {
            $this->recordEvent($row->source_slug, CrawlEvent::KIND_PARSE_DRIFT, $row->url, ['reason' => 'unknown_source']);
            $this->markFailed($row, CrawlErrorCode::UnknownSource, 'Unknown source slug.');

            return;
        }

        $result = $client->fetchQueueRow($row);
        $latencySampleId = app(FetchAttemptRecorder::class)->record($row, $result);
        if (! $result->ok || $result->list === null) {
            $this->onCrawlFailure($row, $source, $result, $activity, $throttle, $latencySampleId);

            return;
        }

        $list = $result->list;
        $terminalItems = config("javmeta_sources.sources.{$row->source_slug}.listing_items_terminal") === true;
        $storedMovies = $terminalItems ? $this->storeMovies($row, $list) : null;

        if (in_array($list->entityType, ['movie', 'gallery'], true)) {
            $terminalNewItems = config("javmeta_sources.sources.{$row->source_slug}.listing_items_terminal") === true
                ? ($storedMovies['new'] ?? 0)
                : null;
            $detail = app(ListingPageRecorder::class)->record($row, $list, $terminalNewItems);
            $this->recordEvent($row->source_slug, $list->entityType === 'gallery' ? 'gallery_listing_parsed' : 'listing_parsed', $row->url, $detail);
        } else {
            $this->recordEvent($row->source_slug, CrawlEvent::KIND_PARSE_DRIFT, $row->url, [
                'entity_type' => $list->entityType,
                'reason' => 'non_movie_listing',
            ]);
        }

        $activity->recordSuccess($source);
        $throttle->onSuccess($source, $latencySampleId);
        $this->markDone($row);
        if (! $terminalItems) {
            $this->storeMovies($row, $list);
        }
    }

    /** @return array{new: int, known: int, skipped: int, failed: int}|null */
    private function storeMovies(CrawlQueue $row, CrawlListResultDto $list): ?array
    {
        $movies = app(ListedMovieStore::class);
        if ($list->entityType === 'movie' && $movies->supports($row->source_slug)) {
            $stored = $movies->store($row->source_slug, $list);
            $this->recordEvent($row->source_slug, 'listed_movies_stored', $row->url, $stored);

            return $stored;
        }

        return null;
    }
}

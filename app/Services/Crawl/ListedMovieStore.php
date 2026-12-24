<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Data\Crawl\MovieDraft;
use App\Enums\CrawlErrorCode;
use App\Models\CrawlQueue;
use App\Observability\Sentry\CrawlFailureReporter;
use App\Services\Persist\MoviePersister;
use JOOservices\CrawlerX\Dto\CrawlItemResultDto;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use JOOservices\CrawlerX\Dto\Entity\MovieDto;
use Throwable;

/**
 * Stores the movies of a listing page at once, for the sources that set `store_listed_movies` (config/javmeta_sources.php).
 * The detail pages stay queued: they add what the listing does not show, such as the cover.
 */
final class ListedMovieStore
{
    public function __construct(
        private readonly CardDraftBuilder $drafts,
        private readonly MoviePersister $movies,
        private readonly CrawlFailureReporter $failures,
    ) {}

    public function supports(string $sourceSlug): bool
    {
        return config("javmeta_sources.sources.{$sourceSlug}.store_listed_movies") === true;
    }

    /** @return array{new: int, known: int, skipped: int, failed: int} */
    public function store(string $sourceSlug, CrawlListResultDto $list): array
    {
        $stored = ['new' => 0, 'known' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($list->items as $item) {
            try {
                $outcome = $this->storeItem($sourceSlug, $item);
            } catch (Throwable $exception) {
                // The detail page of the movie is queued, so one movie that cannot be stored now must not stop the others.
                $this->failures->report($exception, $sourceSlug, CrawlQueue::KIND_LISTING, CrawlErrorCode::WorkerFailed->value);
                $outcome = 'failed';
            }
            $stored[$outcome]++;
        }

        return $stored;
    }

    /** @return 'new'|'known'|'skipped' */
    private function storeItem(string $sourceSlug, CrawlItemResultDto $item): string
    {
        $movie = $item->meta['movie'] ?? null;
        $draft = is_array($movie) ? $this->drafts->build($sourceSlug, MovieDto::fromParsed(null, null, $movie), $item->url) : null;

        return match (true) {
            ! $draft instanceof MovieDraft => 'skipped',
            $this->movies->persistCard($draft) => 'new',
            default => 'known',
        };
    }
}

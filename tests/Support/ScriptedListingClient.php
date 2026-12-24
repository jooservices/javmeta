<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\CrawlQueue;
use App\Services\Crawler\CrawlerxClient;
use App\Services\Crawler\CrawlerxFetchResult;
use Closure;
use JOOservices\CrawlerX\Dto\CrawlItemResultDto;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use JOOservices\CrawlerX\Dto\CrawlPaginationDto;

/** A site whose listing pages come from a callback: page number => item names and whether a next page is offered. */
final class ScriptedListingClient extends CrawlerxClient
{
    /** @var list<int> the pages that were fetched, in order */
    public array $pages = [];

    /** @param Closure(int): (array{items: list<string>, next: bool, type?: string}|null) $site null is a page that cannot be parsed */
    public function __construct(private readonly string $seedUrl, private readonly string $entityType, public Closure $site) {}

    public function pageUrl(int $page): string
    {
        return $page === 1 ? $this->seedUrl : $this->seedUrl . '#page=' . $page;
    }

    public function fetchQueueRow(CrawlQueue $row): CrawlerxFetchResult
    {
        $page = (int) (explode('#page=', (string) $row->url)[1] ?? 1);
        $this->pages[] = $page;
        $content = ($this->site)($page);
        if ($content === null) {
            return CrawlerxFetchResult::failure(self::ERROR_PARSE_FAILED, 'Broken page.');
        }

        return CrawlerxFetchResult::success(new CrawlListResultDto(
            url: (string) $row->url,
            page: $page,
            entityType: $this->entityType,
            items: array_map(fn(string $name): CrawlItemResultDto => new CrawlItemResultDto(
                url: 'https://items.test/' . $name,
                entityType: $this->entityType,
                meta: [],
                nextCrawlType: $content['type'] ?? null,
            ), $content['items']),
            pagination: new CrawlPaginationDto(
                currentPage: $page,
                lastPage: null,
                nextPage: $content['next'] ? $page + 1 : null,
                nextUrl: $content['next'] ? $this->pageUrl($page + 1) : null,
                hasNextPage: $content['next'],
            ),
        ));
    }
}

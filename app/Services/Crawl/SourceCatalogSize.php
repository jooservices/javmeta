<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Services\Crawler\CrawlerxPageReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use JOOservices\CrawlerX\Exceptions\AbstractCrawlerException;

/**
 * How many items the whole catalogue of a source has, as the source itself states it. A source that states no total has an
 * unknown size; nothing is estimated here. The last measurement of each source is kept for MAX_AGE_DAYS.
 */
final class SourceCatalogSize
{
    public const CACHE_KEY = 'javmeta:catalog-coverage:sizes';

    /** Four weekly runs may fail before a size is unknown again. */
    public const MAX_AGE_DAYS = 30;

    public const MEASURED = 'measured';

    public const NOT_STATED = 'not_stated';

    public const FAILED = 'failed';

    public const UNKNOWN = 'unknown';

    public function __construct(private readonly CrawlerxPageReader $pages, private readonly CatalogTotalReader $reader) {}

    /** Whether the source is known to state a total. */
    public function measurable(string $source): bool
    {
        return $this->rule($source) !== [];
    }

    public function url(string $source): ?string
    {
        $url = $this->rule($source)['url'] ?? config("javmeta_sources.sources.{$source}.movie_listing_urls.0");

        return is_string($url) && $url !== '' ? $url : null;
    }

    /** @return array{source: string, status: string, total: int|null, reason: string|null} */
    public function measure(string $source): array
    {
        $url = $this->url($source);
        if (! $this->measurable($source) || $url === null) {
            return $this->result($source, self::UNKNOWN, null, 'The source is not known to state a total.');
        }

        try {
            $page = $this->pages->listing($source, $url);
        } catch (AbstractCrawlerException $exception) {
            return $this->result($source, self::FAILED, null, $exception->getMessage());
        }

        $total = $this->reader->read($this->rule($source), $page->body, $page->headers);
        if ($total === null) {
            return $this->result($source, self::NOT_STATED, null, 'The page does not state one total any more.');
        }
        Cache::forever(self::CACHE_KEY, [...$this->stored(), $source => ['total' => $total, 'url' => $url, 'measured_at' => CarbonImmutable::now()->toIso8601String()]]);

        return $this->result($source, self::MEASURED, $total, null);
    }

    /** @return array<string, array{total: int, url: string, measured_at: string}> the measurements that are not too old */
    public function stored(): array
    {
        /** @var array<string, array{total: int, url: string, measured_at: string}> $sizes */
        $sizes = (array) Cache::get(self::CACHE_KEY, []);
        $oldest = CarbonImmutable::now()->subDays(self::MAX_AGE_DAYS);

        return array_filter($sizes, static fn(array $size): bool => CarbonImmutable::parse($size['measured_at'])->greaterThanOrEqualTo($oldest));
    }

    /** @return array{url?: string, text?: string, json?: string, header?: string} */
    private function rule(string $source): array
    {
        return (array) config("javmeta_catalog_size.sources.{$source}", []);
    }

    /** @return array{source: string, status: string, total: int|null, reason: string|null} */
    private function result(string $source, string $status, ?int $total, ?string $reason): array
    {
        return ['source' => $source, 'status' => $status, 'total' => $total, 'reason' => $reason];
    }
}

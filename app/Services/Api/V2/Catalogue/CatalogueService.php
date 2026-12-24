<?php

declare(strict_types=1);

namespace App\Services\Api\V2\Catalogue;

use App\Http\Api\V2\Envelope;
use App\Repositories\Api\V2\CatalogueRepository;
use App\Repositories\Api\V2\MovieFacetsRepository;
use App\Services\Api\V2\Discovery\ReadCache;

/** Movie and performer lists and their facets, in the shapes of the v2 contract. */
final class CatalogueService
{
    private const MAX_PER_PAGE = 96;

    private const MOVIE_FACETS = 'facets:movies';

    private const PERFORMER_FACETS = 'facets:performers';

    public function __construct(
        private readonly CatalogueRepository $repository,
        private readonly MovieFacetsRepository $movieFacets,
        private readonly Formatter $formatter,
        private readonly CatalogueFilters $filters,
        private readonly ReadCache $cache,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function movies(array $query): array
    {
        [$page, $perPage] = $this->paging($query, 24);
        $sort = (string) ($query['sort'] ?? (($query['q'] ?? '') !== '' ? 'relevance' : 'release_date'));
        $result = $this->repository->movies($query, $sort, $perPage, ($page - 1) * $perPage);

        return ['data' => $this->movieSummaries($result['rows']), 'meta' => Envelope::pagination($page, $perPage, $result['total'])];
    }

    /**
     * Rows of rm_movies shaped as movie summaries with their first cast members.
     *
     * @param list<object> $rows
     * @return list<array<string, mixed>>
     */
    public function movieSummaries(array $rows): array
    {
        $castIds = [];
        foreach ($rows as $row) {
            $castIds[] = array_slice(array_map('intval', array_filter(explode(',', trim((string) $row->performer_ids, '{}')))), 0, 6);
        }

        $cast = [];
        foreach ($this->repository->performersByIds(array_values(array_unique(array_merge(...$castIds ?: [[]])))) as $performer) {
            $cast[(int) $performer->id] = $this->formatter->performer($performer);
        }

        $data = [];
        foreach ($rows as $i => $row) {
            $summary = $this->formatter->movie($row);
            $summary['performers'] = array_values(array_filter(array_map(static fn(int $id): ?array => $cast[$id] ?? null, $castIds[$i])));
            $data[] = $summary;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function performers(array $query): array
    {
        [$page, $perPage] = $this->paging($query, 24);
        $sort = (string) ($query['sort'] ?? (($query['in_movies'] ?? null) === '1' ? 'movies' : 'featured'));
        $result = $this->repository->performers($query, $sort, $perPage, ($page - 1) * $perPage);

        return ['data' => array_map($this->formatter->performer(...), $result['rows']), 'meta' => Envelope::pagination($page, $perPage, $result['total'])];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function movieFacets(array $query): array
    {
        if ($this->filters->filtersMovies($query)) {
            return $this->movieFacets->facets($query);
        }

        return $this->cache->remember(self::MOVIE_FACETS, ReadCache::UNTIL_REFRESH_SECONDS, fn(): array => $this->movieFacets->facets([]));
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function performerFacets(array $query): array
    {
        if ($this->filters->filtersPerformers($query)) {
            return $this->repository->performerFacets($query);
        }

        return $this->cache->remember(self::PERFORMER_FACETS, ReadCache::UNTIL_REFRESH_SECONDS, fn(): array => $this->repository->performerFacets([]));
    }

    /** Recounts the facets of the whole catalogue, the answer every visitor without a filter gets. */
    public function warmFacets(): void
    {
        $this->cache->refresh(self::MOVIE_FACETS, ReadCache::UNTIL_REFRESH_SECONDS, fn(): array => $this->movieFacets->facets([]));
        $this->cache->refresh(self::PERFORMER_FACETS, ReadCache::UNTIL_REFRESH_SECONDS, fn(): array => $this->repository->performerFacets([]));
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: int, 1: int}
     */
    private function paging(array $query, int $default): array
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($query['per_page'] ?? $default) ?: $default));

        return [max(1, (int) ($query['page'] ?? 1) ?: 1), $perPage];
    }
}

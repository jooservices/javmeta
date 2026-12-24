<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Data\Crawl\MovieDraft;
use App\Models\CrawlQueue;
use App\Services\Normalize\NormalizationFailedException;
use App\Services\Normalize\SourceNormalizerRegistry;
use App\Services\Persist\MoviePersister;
use App\Support\Code\SiteCodeCanonicalizer;
use Carbon\CarbonImmutable;
use JOOservices\CrawlerX\Dto\Entity\MovieDto;
use JOOservices\CrawlerX\Dto\Entity\PerformerDto;

/**
 * Finds the movies of a performer from the performer page, for the sources that set `performer_movies`
 * (config/javmeta_sources.php): the movie cards already on the page are stored without another request, the next page of
 * the list is queued, and a source whose parser returns no cards gets the movie listing of the performer queued instead.
 */
final class PerformerMovieDiscovery
{
    public function __construct(
        private readonly SourceNormalizerRegistry $normalizers,
        private readonly MoviePersister $movies,
        private readonly CrawlQueueService $queue,
    ) {}

    public function supports(string $sourceSlug): bool
    {
        return $this->settings($sourceSlug) !== [];
    }

    /** Page 2 and later of the movie list of a performer: the profile was already stored from page 1. */
    public function isFurtherPage(string $sourceSlug, string $url): bool
    {
        $parameter = $this->settings($sourceSlug)['further_page_parameter'] ?? null;
        if (! is_string($parameter)) {
            return false;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$parameter]);
    }

    /**
     * @param  array<array-key, mixed>  $profile  the CrawlerX performer metadata: `filmography` cards and `filmography_next_url`
     * @return array{cards: int, new: int, known: int, skipped: int}|null null when the source does not discover movies this way
     */
    public function discover(string $sourceSlug, string $performerExternalId, array $profile): ?array
    {
        $settings = $this->settings($sourceSlug);
        if ($settings === []) {
            return null;
        }

        $cards = is_array($profile['filmography'] ?? null) ? array_values($profile['filmography']) : [];
        $found = ['cards' => count($cards), 'new' => 0, 'known' => 0, 'skipped' => 0];
        foreach ($cards as $card) {
            $draft = is_array($card) ? $this->draft($sourceSlug, $performerExternalId, $card) : null;
            $outcome = match (true) {
                ! $draft instanceof MovieDraft => 'skipped',
                $this->movies->persistCard($draft) => 'new',
                default => 'known',
            };
            $found[$outcome]++;
        }

        $nextUrl = $profile['filmography_next_url'] ?? null;
        if (is_string($nextUrl) && $nextUrl !== '') {
            $this->queue->enqueue($nextUrl, $sourceSlug, CrawlQueue::KIND_PERFORMER_DETAIL);
        }

        $listingUrl = $settings['listing_url'] ?? null;
        if (is_string($listingUrl) && preg_match('/^[a-z0-9]+$/i', $performerExternalId) === 1) {
            $this->queue->enqueue(str_replace('{id}', $performerExternalId, $listingUrl), $sourceSlug, CrawlQueue::KIND_LISTING);
        }

        return $found;
    }

    /**
     * A card needs its own product code, title and URL. The code is never derived from the title or the URL: a title such as
     * "Blowjob 70" looks like a code.
     *
     * @param  array<array-key, mixed>  $card
     */
    private function draft(string $sourceSlug, string $performerExternalId, array $card): ?MovieDraft
    {
        $movie = MovieDto::fromParsed(null, null, [
            ...array_filter($card, is_string(...), ARRAY_FILTER_USE_KEY),
            'performers' => [new PerformerDto(externalId: $performerExternalId)],
        ]);
        $url = $card['url'] ?? null;
        $normalizer = $this->normalizers->forSlug($sourceSlug);
        if (! is_string($url) || trim($url) === '' || $normalizer === null || SiteCodeCanonicalizer::resolve($sourceSlug, [$movie->code]) === null) {
            return null;
        }

        try {
            return $normalizer->normalizeMovie($movie, $movie->metadata, $sourceSlug, trim($url), CarbonImmutable::now());
        } catch (NormalizationFailedException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function settings(string $sourceSlug): array
    {
        /** @var array<string, mixed> $settings */
        $settings = (array) config("javmeta_sources.sources.{$sourceSlug}.performer_movies", []);

        return $settings;
    }
}

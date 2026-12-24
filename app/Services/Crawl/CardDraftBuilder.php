<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use App\Data\Crawl\MovieDraft;
use App\Services\Normalize\NormalizationFailedException;
use App\Services\Normalize\SourceNormalizerRegistry;
use App\Support\Code\SiteCodeCanonicalizer;
use Carbon\CarbonImmutable;
use JOOservices\CrawlerX\Dto\Entity\MovieDto;

/** Turns a movie seen in a list into the draft MoviePersister::persistCard() stores. */
final class CardDraftBuilder
{
    public function __construct(private readonly SourceNormalizerRegistry $normalizers) {}

    /**
     * A card needs its own product code, title and URL. The code is never derived from the title or the URL: a title such as
     * "Blowjob 70" looks like a code.
     */
    public function build(string $sourceSlug, MovieDto $movie, string $url): ?MovieDraft
    {
        $normalizer = $this->normalizers->forSlug($sourceSlug);
        if (trim($url) === '' || $normalizer === null || SiteCodeCanonicalizer::resolve($sourceSlug, [$movie->code]) === null) {
            return null;
        }

        try {
            return $normalizer->normalizeMovie($movie, $movie->metadata, $sourceSlug, trim($url), CarbonImmutable::now());
        } catch (NormalizationFailedException) {
            return null;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Crawler;

use App\Services\Crawl\CrawlerxFetchMethodPlan;
use JOOservices\CrawlerX\Dto\FetchResultDto;
use JOOservices\CrawlerX\Dto\SiteProfileDto;
use JOOservices\CrawlerX\Enums\CrawlType;
use JOOservices\CrawlerX\Exceptions\AdapterNotFoundException;
use JOOservices\CrawlerX\Fetch\FetchPlanResolver;
use JOOservices\CrawlerX\Registry\FileAdapterManifestRegistry;

/**
 * Fetches one listing page of a source as it was served, through the same CrawlerX fetch chain, method order and login as a crawl.
 * For figures the page states that CrawlerX does not parse. Throws the CrawlerX exceptions of a failed fetch.
 */
final class CrawlerxPageReader
{
    private const DEADLINE_SECONDS = 90;

    public function __construct(
        private readonly CrawlerxFetchChainFactory $chains,
        private readonly CrawlerxFetchMethodPlan $plan,
        private readonly FileAdapterManifestRegistry $manifests,
        private readonly FetchPlanResolver $methods,
    ) {}

    public function listing(string $sourceSlug, string $url): FetchResultDto
    {
        $manifest = $this->manifests->get($sourceSlug) ?? throw new AdapterNotFoundException($sourceSlug);
        $profile = SiteProfileDto::fromManifest($manifest);
        $options = $this->plan->optionsFor($sourceSlug, $url, self::DEADLINE_SECONDS);
        $logins = new LaravelConfigLoginCookieProvider(static fn(): SourceLoginCookieStore => app(SourceLoginCookieStore::class));

        return $this->chains->create($logins)->fetch($url, $profile, $this->methods->resolve($profile, $options->fetch), $options, CrawlType::Listing);
    }
}

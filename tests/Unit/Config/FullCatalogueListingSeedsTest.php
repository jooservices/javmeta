<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use JOOservices\CrawlerX\Adapters\CaribbeanCom\Types\Listing as CaribbeanListing;
use JOOservices\CrawlerX\Adapters\CaribbeanCom\CaribbeanComCrawler;
use JOOservices\CrawlerX\Adapters\JavMenu\JavMenuCrawler;
use JOOservices\CrawlerX\Adapters\Xcity\Types\Listing as XcityListing;
use JOOservices\CrawlerX\Adapters\Xcity\XcityCrawler;
use JOOservices\CrawlerX\Dto\CrawlRequestDto;
use JOOservices\CrawlerX\Enums\CrawlType;
use JOOservices\CrawlerX\Services\ClientFactory;
use ReflectionClass;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

final class FullCatalogueListingSeedsTest extends TestCase
{
    public function test_caribbeancom_catalogue_seed_matches_the_listing_fixture_and_config(): void
    {
        $url = 'https://en.caribbeancom.com/eng/listpages/all1.htm';
        self::assertContains($url, config('javmeta_sources.sources.caribbeancom.movie_listing_urls'));
        self::assertSame('https://en.caribbeancom.com', config('javmeta_sources.sources.caribbeancom.base_url'));

        $fixture = file_get_contents(base_path('vendor/jooservices/crawlerx/tests/Fixtures/caribbeancom/listing.html'));
        self::assertIsString($fixture);
        self::assertGreaterThan(0, (new Crawler($fixture))->filter('.grid-item .entry')->count());
        self::assertTrue(is_subclass_of(CaribbeanListing::class, \JOOservices\CrawlerX\Adapters\AbstractHtmlType::class));
        self::assertTrue(method_exists(CaribbeanComCrawler::class, 'listing'));
    }

    public function test_xcity_seed_uses_the_movie_listing_route_without_inventing_catalogue_ids(): void
    {
        $seed = 'https://xxx.xcity.jp/avod/list/?style=simple';
        self::assertSame([$seed], config('javmeta_sources.sources.xcity.movie_listing_urls'));

        $crawler = new XcityCrawler(new ClientFactory());
        $route = (new ReflectionClass(XcityCrawler::class))->getMethod('resolveListingType');
        self::assertSame(XcityListing::class, $route->invoke($crawler, new CrawlRequestDto($seed, CrawlType::Listing)));
    }

    public function test_javmenu_uncensored_seed_is_recognized_and_source_flag_is_unchanged(): void
    {
        $url = 'https://javmenu.com/uncensored';
        self::assertContains($url, config('javmeta_sources.sources.javmenu.movie_listing_urls'));
        self::assertFalse(config('javmeta_sources.sources.javmenu.enabled'));

        $crawler = new JavMenuCrawler(new ClientFactory());
        $rules = (new ReflectionClass(JavMenuCrawler::class))->getMethod('urlDetectRules')->invoke($crawler);
        $listingMatched = false;
        foreach ($rules as $rule) {
            if ($rule->crawlType === CrawlType::Listing && $rule->matches($url, '/uncensored', '')) {
                $listingMatched = true;
            }
        }
        self::assertTrue($listingMatched);
    }

    public function test_javdatabase_terminal_movie_listing_is_configured_without_a_detail_type(): void
    {
        self::assertSame(['https://www.javdatabase.com/movies/'], config('javmeta_sources.sources.javdatabase.movie_listing_urls'));
        self::assertTrue(config('javmeta_sources.sources.javdatabase.store_listed_movies'));
        self::assertTrue(config('javmeta_sources.sources.javdatabase.listing_items_terminal'));
        self::assertTrue(class_exists(\JOOservices\CrawlerX\Adapters\JavDatabase\Types\Listing::class));
        self::assertFalse(class_exists(\JOOservices\CrawlerX\Adapters\JavDatabase\Types\MovieDetail::class));
    }
}

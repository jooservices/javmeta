<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use JOOservices\CrawlerX\Adapters\AvWiki\Site;
use Tests\TestCase;

/** JOOXCR-776: the avwiki listing is read 100 posts per page, the WordPress REST maximum. */
final class AvwikiListingPageSizeTest extends TestCase
{
    public function test_the_seed_url_asks_for_one_hundred_posts_per_page(): void
    {
        $urls = config('javmeta_sources.sources.avwiki.movie_listing_urls');

        $this->assertSame(['https://av-wiki.net/wp-json/wp/v2/posts?per_page=100&page=1&_embed=1'], $urls);
        $this->assertSame(100, Site::pageSize($urls[0]));
    }

    public function test_the_next_page_of_the_chain_keeps_the_page_size_of_its_seed(): void
    {
        $seed = config('javmeta_sources.sources.avwiki.movie_listing_urls.0');

        $this->assertSame(
            'https://av-wiki.net/wp-json/wp/v2/posts?per_page=100&page=2&_embed=1',
            Site::listingPageUrl($seed, 2),
        );
    }

    public function test_a_chain_queued_before_the_change_keeps_twenty_posts_per_page(): void
    {
        $old = 'https://av-wiki.net/wp-json/wp/v2/posts?per_page=20&page=2025&_embed=1';

        $this->assertSame(
            'https://av-wiki.net/wp-json/wp/v2/posts?per_page=20&page=2026&_embed=1',
            Site::listingPageUrl($old, 2026),
        );
    }
}

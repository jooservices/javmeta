<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** JOOXCR-345: bulk discovery comes from more movies per request, never from more requests. */
final class BulkDiscoverySourcesConfigTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function sources(): array
    {
        return ['javdatabase' => ['javdatabase'], 'javlibrary' => ['javlibrary']];
    }

    #[DataProvider('sources')]
    public function test_the_default_request_gap_is_not_lowered(string $slug): void
    {
        /** @var array<string, mixed> $source */
        $source = config('javmeta_sources.sources.' . $slug);

        self::assertGreaterThanOrEqual(10, $source['gap_seconds_default']);
        self::assertGreaterThanOrEqual(5, $source['gap_seconds_min']);
        self::assertGreaterThanOrEqual(45, $source['gap_seconds_max']);
    }

    public function test_the_default_dispatch_limits_are_not_raised(): void
    {
        self::assertLessThanOrEqual(50, config('javmeta_queues.feed_pool_limit'));
        self::assertLessThanOrEqual(4, config('javmeta_queues.per_source_inflight'));
        self::assertLessThanOrEqual(8, config('javmeta_queues.browser_inflight'));
        self::assertLessThanOrEqual(60, config('javmeta_queues.pacing_horizon_seconds'));
        self::assertSame([], config('javmeta_queues.source_gap_overrides'));
    }

    public function test_javlibrary_performers_are_seeded_from_every_letter_the_site_links(): void
    {
        $seeds = config('javmeta_sources.sources.javlibrary.performer_listing_urls');
        preg_match_all('~href="(/en/star_list\.php\?prefix=[A-Z])"~', (string) file_get_contents(base_path('tests/Fixtures/crawlerx/javlibrary/performer-listing-live.html')), $links);
        $linked = array_map(static fn(string $path): string => 'https://www.javlibrary.com' . $path, array_unique($links[1]));

        self::assertCount(25, $linked, 'The captured page is letter A and links the other 25.');
        self::assertSame([], array_values(array_diff($linked, $seeds)));
        self::assertContains('https://www.javlibrary.com/en/star_list.php?prefix=A', $seeds);
        self::assertLessThanOrEqual(50, count($seeds) + count(config('javmeta_sources.sources.javlibrary.movie_listing_urls')), 'crawler:seed queues at most 50 seeds of a source.');
    }
}

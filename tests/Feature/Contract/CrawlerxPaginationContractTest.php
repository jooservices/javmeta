<?php

declare(strict_types=1);

namespace Tests\Feature\Contract;

use App\Models\CrawlQueue;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A listing (or performer listing) keeps the crawl going: the next page of every paged fixture must be queued as
 * another row of the same kind. The fixtures listed in SINGLE_PAGE are pages the site really shows in one piece.
 */
final class CrawlerxPaginationContractTest extends CrawlerxContractTestCase
{
    /** @var list<string> */
    private const SINGLE_PAGE = [
        'caribbeancom|listing.html',
        'duga|listing-ranking.html',
        'fc2|listing.html',
        'avfan_profiles|listing-cup-a.html',
        'tokyohot|listing.html',
        // The XCity index pages (all idols, a kana row) lead to the real paged lists rather than to a page 2.
        'xcity|performer-index.html',
        'xcity|performer-kana-a.html',
        // These captured Maker CMS release/genre pages have no next-page link.
        'attackers|list-2026-12-01.html',
        'dasdas|list-2026-11-24.html',
        'dasdas|list-genre-335.html',
        'fitch|list-2026-12-01.html',
        'ideapocket|list-2026-12-01.html',
        'kawaiikawaii|list-2026-11-03.html',
        'kawaiikawaii|list-2026-12-01.html',
        'madonna|list-2026-12-01.html',
        'moodyz|list-2026-11-03.html',
        'moodyz|list-2026-12-01.html',
        'premiumbeauty|list-2026-11-17.html',
        'premiumbeauty|list-genre-218.html',
        's1|list-2026-11-24.html',
        // JOOXCR-720: captured pages of the staged sources that show no next-page link (a year page, release and
        // reserve lists with a carousel only, and a one-work page). The hourly page-one reread picks up new titles.
        'comma|listing-2024.html',
        'fairway|list-release.html',
        'fairway|list-reserve.html',
        'muteki|listing-page1.html',
        // JOOXCR-744 and JOOXCR-745: the last page of a listing has no next page by definition.
        'aisex|listing-last-page.html',
        'yuira|listing-last-page.html',
        // JOOXCR-755: captured release-day, genre, maker and index pages that show no next-page link.
        'avactress|performers-popular.html',
        'befreebe|list-2026-12-01.html',
        'bi|list-2026-11-24.html',
        'bibian|list-2026-11-10.html',
        'bibian|list-genre-352.html',
        'bomb|index.html',
        'dahlia|actress-list.html',
        'dandy|genre-dandy-shukan.html',
        'dandy|label-dandy.html',
        'ebody|list-2026-11-17.html',
        'falenogroup|maker-noskn.html',
        'gravurech|listing-new-photo-page-6.html',
        'hajimekikaku|list-2026-11-17.html',
        'hhh|list-2026-11-10.html',
        'hhh|list-2026-11-24.html',
        'honnaka|list-2026-11-24.html',
        'indies|actpage.html',
        'kirakira|list-2026-11-17.html',
        'miman|list-2024-01-02.html',
        'mko|list-2026-11-24.html',
        'muku|list-2026-11-17.html',
        'mvg|list-2026-11-17.html',
        'nanpajapan|list-2026-12-01.html',
        'nanpajapan|list-genre-333.html',
        'next11|list-ym-202611.html',
        'opera|list-2023-08-22.html',
        'oppai|list-2026-11-17.html',
        'plum|listing-home.html',
        'rocket|works-actress-nijimura-yumi.html',
        'rookie|list-2026-10-13.html',
        'rookie|list-2026-11-10.html',
        'tameikegoro|list-2026-11-17.html',
        'tosatsu|list-2026-12-01.html',
        'vav|list-2021-02-01.html',
        'vav|list-2022-05-03.html',
        'wanz|list-2026-12-01.html',
    ];

    /** @return array<string, array{string, string, string, string}> */
    public static function fixtures(): array
    {
        return array_filter(
            self::crawlerxFixtures(),
            static fn(array $f): bool => in_array($f[1], [CrawlQueue::KIND_LISTING, CrawlQueue::KIND_PERFORMER_LISTING], true)
                && ! in_array($f[0] . '|' . basename($f[3]), self::SINGLE_PAGE, true),
        );
    }

    #[DataProvider('fixtures')]
    public function test_the_next_page_is_queued(string $slug, string $kind, string $url, string $bodyPath): void
    {
        $this->source($slug);
        $row = $this->claimedRow($slug, $url, $kind);
        $this->respondWithFixture($url, $bodyPath);
        $this->dispatchFor($row);

        self::assertSame(CrawlQueue::STATUS_DONE, $row->refresh()->status, "row failed: {$row->last_error}");
        self::assertTrue(
            CrawlQueue::query()->where('source_slug', $slug)->where('kind', $kind)->where('url', '!=', $url)->exists(),
            "{$slug}: no next page was queued after " . basename($bodyPath),
        );
    }
}

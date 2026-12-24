<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Data\Crawl\MovieDraft;
use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Services\Crawl\CardDraftBuilder;
use App\Services\Crawler\CrawlerxClient;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use JOOservices\CrawlerX\Dto\Entity\MovieDto;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Contract\CrawlerxContractTestCase;

/**
 * A source stores the movies of its listing pages only when EVERY card of its captured listing fixtures drafts a movie with the
 * product code the card carries (JOOXCR-767). The evidence for the sources that stay off is in docs/03-operations/queue.md.
 */
final class ListedMovieSourcesTest extends CrawlerxContractTestCase
{
    private const FLAGGED = ['caribbeancom', 'caribbeancompr'];

    private const NOT_FLAGGED = ['javmenu', 'javbus'];

    /** @return array<string, array{string, string, string}> */
    public static function listings(): array
    {
        $cases = [];
        foreach (self::crawlerxFixtures('listing') as $name => [$slug, , $url, $bodyPath]) {
            if (in_array($slug, self::FLAGGED, true)) {
                $cases[$name] = [$slug, $url, $bodyPath];
            }
        }

        return $cases;
    }

    public function test_exactly_the_sources_with_a_proved_card_store_their_listed_movies(): void
    {
        /** @var array<string, array<string, mixed>> $sources */
        $sources = config('javmeta_sources.sources');
        $flagged = array_keys(array_filter($sources, static fn(array $source): bool => ($source['store_listed_movies'] ?? false) === true));

        self::assertSame(['javdatabase', 'caribbeancom', 'caribbeancompr', 'avwiki'], $flagged);
        foreach (self::NOT_FLAGGED as $slug) {
            self::assertArrayNotHasKey('store_listed_movies', $sources[$slug]);
        }
    }

    #[DataProvider('listings')]
    public function test_every_card_of_a_captured_listing_drafts_a_movie_with_its_real_product_code(string $slug, string $url, string $bodyPath): void
    {
        $list = $this->parsed($slug, $url, $bodyPath);

        self::assertNotSame([], $list->items);
        foreach ($list->items as $item) {
            $movie = $item->meta['movie'] ?? null;
            self::assertIsArray($movie, $item->url);
            self::assertNotSame('', trim((string) ($movie['code'] ?? '')), "{$item->url} has no code");
            $draft = app(CardDraftBuilder::class)->build($slug, MovieDto::fromParsed(null, null, $movie), $item->url);

            self::assertInstanceOf(MovieDraft::class, $draft, "{$slug}: the card {$item->url} drafts no movie");
            self::assertSame('CARIBBEANCOM-' . str_replace('_', '-', (string) $movie['code']), $draft->code);
            self::assertSame($item->url, $draft->sourceUrl);
            self::assertTrue($draft->titleEn !== null || $draft->titleJp !== null, "{$item->url} has no title");
        }
    }

    #[DataProvider('listings')]
    public function test_a_card_without_a_code_drafts_nothing_and_is_never_given_one_from_its_title_or_url(string $slug, string $url, string $bodyPath): void
    {
        $item = $this->parsed($slug, $url, $bodyPath)->items[0];
        $movie = $item->meta['movie'];
        $movie['code'] = null;
        $movie['title'] = 'Blowjob 70';

        self::assertNull(app(CardDraftBuilder::class)->build($slug, MovieDto::fromParsed(null, null, $movie), $item->url));
    }

    public function test_the_card_of_caribbeancom_is_completed_by_its_detail_page_without_losing_a_field(): void
    {
        $slug = 'caribbeancom';
        $listing = self::crawlerxFixtures('listing')['caribbeancom/listing.html'];
        $detail = self::crawlerxFixtures('detail')['caribbeancom/detail.html'];
        $this->source($slug);
        $this->respondWithFixture($listing[2], $listing[3]);
        $row = $this->claimedRow($slug, $listing[2], CrawlQueue::KIND_LISTING);
        $this->dispatchFor($row);
        self::assertSame(CrawlQueue::STATUS_DONE, $row->refresh()->status, (string) $row->last_error);

        $cardUrl = 'https://en.caribbeancom.com/eng/moviepages/090826-001/index.html';
        $movie = Movie::query()->where('code_normalized', 'CARIBBEANCOM090826001')->firstOrFail();
        self::assertSame(20, Movie::query()->count());
        self::assertSame(20, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->where('status', CrawlQueue::STATUS_PENDING)->count());
        self::assertNull($movie->cover_url);
        self::assertSame('2026-09-08', substr((string) $movie->release_date, 0, 10));
        $before = array_filter($movie->only(['title_en', 'title_jp', 'release_date']), static fn(mixed $value): bool => $value !== null);
        $performers = $movie->performers()->count();
        self::assertSame(1, $performers);

        $this->respondWithFixture($cardUrl, $detail[3]);
        $detailRow = CrawlQueue::query()->where('url', $cardUrl)->where('kind', CrawlQueue::KIND_DETAIL)->firstOrFail();
        $detailRow->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
        $this->dispatchFor($detailRow);

        self::assertSame(CrawlQueue::STATUS_DONE, $detailRow->refresh()->status, (string) $detailRow->last_error);
        $movie->refresh();
        self::assertSame(20, Movie::query()->count(), 'The detail page completes the stored movie; it adds no second one.');
        self::assertNotNull($movie->cover_url);
        foreach (array_keys($before) as $field) {
            self::assertNotNull($movie->{$field}, "The detail page lost {$field}.");
        }
        self::assertGreaterThanOrEqual($performers, $movie->performers()->count());
    }

    private function parsed(string $slug, string $url, string $bodyPath): CrawlListResultDto
    {
        $this->source($slug);
        $this->respondWithFixture($url, $bodyPath);
        $list = app(CrawlerxClient::class)->fetchListing($slug, $url)->list;
        self::assertInstanceOf(CrawlListResultDto::class, $list);

        return $list;
    }
}

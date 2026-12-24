<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Data\Crawl\MovieDraft;
use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieCode;
use App\Models\MovieObservation;
use App\Models\MoviePerformer;
use App\Models\Performer;
use App\Models\PerformerSource;
use App\Models\ReviewFlag;
use App\Models\Source;
use App\Services\Crawl\PerformerMovieDiscovery;
use App\Services\Persist\MoviePersister;
use JOOservices\Client\Testing\TestResponse;
use Tests\Feature\Contract\CrawlerxContractTestCase;

/** JOOXCR-345: a performer page lists many movies; one request must yield all of them, with the real CrawlerX parser on captured pages. */
final class PerformerMovieDiscoveryTest extends CrawlerxContractTestCase
{
    private const JAVDATABASE_PERFORMER = 'https://www.javdatabase.com/idols/yua-mikami/';

    private const JAVLIBRARY_PERFORMER = 'https://www.javlibrary.com/en/vl_star.php?s=ayubu';

    private const JAVLIBRARY_MOVIES = 'https://www.javlibrary.com/en/vl_star.php?&mode=2&s=ayubu';

    public function test_one_javdatabase_performer_page_stores_every_movie_card_without_a_detail_fetch(): void
    {
        $this->source('javdatabase');

        $row = $this->crawl('javdatabase', self::JAVDATABASE_PERFORMER, CrawlQueue::KIND_PERFORMER_DETAIL, 'detail_yua_mikami.html');

        self::assertSame(CrawlQueue::STATUS_DONE, $row->status);
        self::assertCount(1, $this->requestedUrls());
        self::assertSame(18, Movie::query()->count(), 'The captured page shows 18 movies.');
        self::assertSame(0, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count(), 'CrawlerX cannot read a javdatabase movie page.');
        $movie = Movie::query()->where('code_normalized', 'OFJE672')->firstOrFail();
        self::assertSame('A stunningly beautiful woman from another dimension is going to eat my dick. Divine Blowjob 70', $movie->title_en);
        self::assertNull($movie->title_jp);
        self::assertSame('2026-11-06', $movie->release_date?->format('Y-m-d'));
        self::assertSame('S1 Number One Style', $movie->maker);
        self::assertSame('https://www.javdatabase.com/covers/thumb/of/ofje00672ps.webp', $movie->cover_thumb_url);
        self::assertNull($movie->cover_url, 'The image of a card is a thumbnail; the full cover stays open for a detail page.');
        self::assertSame(2, $movie->completeness_tier, 'Code, title, cover, date, maker and one performer are six of the eleven fields.');
        $performer = Performer::query()->where('external_id', 'yua-mikami')->firstOrFail();
        self::assertSame(18, MoviePerformer::query()->where('performer_id', $performer->id)->count());
        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'javdatabase', 'kind' => 'performer_movies_parsed']);
    }

    public function test_the_next_page_of_the_movies_of_a_performer_is_queued_and_keeps_the_stored_profile(): void
    {
        $this->source('javdatabase');
        $this->crawl('javdatabase', self::JAVDATABASE_PERFORMER, CrawlQueue::KIND_PERFORMER_DETAIL, 'detail_yua_mikami.html');
        $next = self::JAVDATABASE_PERFORMER . '?ipage=2';
        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'javdatabase', 'url' => $next, 'kind' => CrawlQueue::KIND_PERFORMER_DETAIL, 'status' => CrawlQueue::STATUS_PENDING]);
        $before = Performer::query()->where('external_id', 'yua-mikami')->firstOrFail();
        Movie::query()->where('code_normalized', 'OFJE672')->firstOrFail()->codes()->delete();
        CrawlQueue::query()->where('url', $next)->delete();

        // The site renders every page of the list with the same template, so the captured page stands in for page 2.
        $row = $this->crawl('javdatabase', $next, CrawlQueue::KIND_PERFORMER_DETAIL, 'detail_yua_mikami.html');

        self::assertSame(CrawlQueue::STATUS_DONE, $row->status);
        $after = Performer::query()->where('external_id', 'yua-mikami')->firstOrFail();
        self::assertSame(self::JAVDATABASE_PERFORMER, $after->profile_url);
        self::assertEquals($before->getAttribute('attrs'), $after->getAttribute('attrs'));
        $this->assertDatabaseHas('movie_codes', ['code_normalized' => 'OFJE672', 'source_slug' => 'javdatabase']);
    }

    public function test_a_page_of_cards_counts_as_one_request_for_the_gap_of_the_source(): void
    {
        $source = $this->source('javdatabase');
        $source->forceFill(['gap_seconds_min' => 5, 'gap_seconds_default' => 10, 'gap_seconds_max' => 45, 'gap_seconds_current' => 25])->save();

        $this->crawl('javdatabase', self::JAVDATABASE_PERFORMER, CrawlQueue::KIND_PERFORMER_DETAIL, 'detail_yua_mikami.html');

        self::assertSame(23.0, (float) Source::query()->findOrFail('javdatabase')->gap_seconds_current, 'One success lowers the gap once (10 percent of 25 - 5), not once per card.');
    }

    public function test_a_javlibrary_performer_queues_its_movie_listing_and_the_listing_queues_the_movies(): void
    {
        $this->source('javlibrary');

        $this->crawl('javlibrary', self::JAVLIBRARY_PERFORMER, CrawlQueue::KIND_PERFORMER_DETAIL, 'performer-detail-ayubu-live.html');

        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'javlibrary', 'url' => self::JAVLIBRARY_MOVIES, 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_PENDING]);
        CrawlQueue::query()->where('url', self::JAVLIBRARY_MOVIES)->delete();

        $listing = $this->crawl('javlibrary', self::JAVLIBRARY_MOVIES, CrawlQueue::KIND_LISTING, 'performer-detail-ayubu-live.html');

        self::assertSame(CrawlQueue::STATUS_DONE, $listing->status, (string) $listing->last_error);
        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'javlibrary', 'url' => 'https://www.javlibrary.com/en/javlii3j34.html', 'kind' => CrawlQueue::KIND_DETAIL]);
    }

    public function test_one_javlibrary_listing_page_discovers_every_listed_movie_and_the_next_page(): void
    {
        $this->source('javlibrary');

        $this->crawl('javlibrary', self::JAVLIBRARY_MOVIES, CrawlQueue::KIND_LISTING, 'listing-live.html');

        self::assertSame(20, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
        self::assertSame(2, CrawlQueue::query()->where('kind', CrawlQueue::KIND_LISTING)->count());
    }

    public function test_a_source_without_performer_movies_is_left_alone(): void
    {
        $this->source('warashi');
        config()->offsetUnset('javmeta_sources.sources.javdatabase.performer_movies');

        $found = $this->discovery()->discover('javdatabase', 'someone', ['filmography' => [$this->card()], 'filmography_next_url' => 'https://www.javdatabase.com/idols/someone/?ipage=2']);

        self::assertNull($found);
        self::assertSame(0, Movie::query()->count());
        self::assertSame(0, CrawlQueue::query()->count());
    }

    public function test_a_card_without_a_product_code_a_title_or_a_url_is_skipped_and_never_guessed_from_the_title(): void
    {
        $this->source('javdatabase');

        $found = $this->discovery()->discover('javdatabase', 'someone', ['filmography' => [
            $this->card(['code' => null, 'title' => 'Divine Blowjob 70']),
            $this->card(['code' => 'Ryoka Nobeoka']),
            $this->card(['title' => null]),
            $this->card(['url' => null]),
            'not a card',
            $this->card(['code' => 'ABC-123']),
        ]]);

        self::assertSame(['cards' => 6, 'new' => 1, 'known' => 0, 'skipped' => 5], $found);
        self::assertSame(['ABC123'], Movie::query()->pluck('code_normalized')->all());
    }

    public function test_a_card_of_a_movie_the_source_already_described_only_adds_the_performer(): void
    {
        $this->source('javdatabase');
        $performer = Performer::factory()->create(['source_slug' => 'javdatabase', 'external_id' => 'second']);
        PerformerSource::query()->create(['performer_id' => $performer->id, 'source_performer_id' => $performer->id, 'site_slug' => 'javdatabase', 'external_id' => 'second', 'mongo_id' => 'p1', 'crawled_at' => now()]);
        $movie = app(MoviePersister::class)->persist(MovieDraft::from(
            sourceSlug: 'javdatabase',
            sourceUrl: 'https://www.javdatabase.com/movies/abc-123/',
            code: 'ABC-123',
            titleEn: 'The full title',
            runtimeMinutes: 120,
            maker: 'Maker',
            label: 'Label',
            series: 'Series',
        ));
        $observations = MovieObservation::query()->count();
        $code = MovieCode::query()->firstOrFail()->getAttributes();
        $this->travel(1)->days();

        $found = $this->discovery()->discover('javdatabase', 'second', ['filmography' => [$this->card(['code' => 'ABC-123', 'title' => 'The short title'])]]);

        self::assertSame(['cards' => 1, 'new' => 0, 'known' => 1, 'skipped' => 0], $found);
        $movie->refresh();
        self::assertSame('The full title', $movie->title_en);
        self::assertSame(120, $movie->runtime_minutes);
        self::assertSame($observations, MovieObservation::query()->count());
        self::assertSame($code, MovieCode::query()->firstOrFail()->getAttributes());
        self::assertSame(0, ReviewFlag::query()->count());
        $this->assertDatabaseHas('movie_performers', ['movie_id' => $movie->id, 'performer_id' => $performer->id, 'source_slug' => 'javdatabase']);
    }

    public function test_a_card_of_a_movie_from_another_source_adds_values_and_reports_no_missing_field(): void
    {
        $this->source('javdatabase');
        $movie = app(MoviePersister::class)->persist(MovieDraft::from(sourceSlug: 'onejav', sourceUrl: 'https://onejav.com/torrent/abc123', code: 'ABC-123', titleJp: '題名', runtimeMinutes: 120, label: 'Label'));

        $this->discovery()->discover('javdatabase', 'someone', ['filmography' => [$this->card(['code' => 'ABC-123'])]]);

        $movie->refresh();
        self::assertSame(1, Movie::query()->count());
        self::assertSame(['題名', 'A title', 120, 'Label', 'A maker'], [$movie->title_jp, $movie->title_en, $movie->runtime_minutes, $movie->label, $movie->maker]);
        self::assertSame(0, MovieObservation::query()->where('source_slug', 'javdatabase')->whereNull('value')->count(), 'A card that does not show a field says nothing about it.');
    }

    public function test_performers_crawled_before_the_discovery_are_caught_up_without_a_request(): void
    {
        $this->source('javdatabase');
        $this->source('javlibrary');
        Performer::factory()->create(['source_slug' => 'javdatabase', 'external_id' => 'someone', 'attrs' => ['extra' => ['filmography' => [$this->card()], 'filmography_next_url' => 'https://www.javdatabase.com/idols/someone/?ipage=2']]]);
        Performer::factory()->create(['source_slug' => 'javlibrary', 'external_id' => 'ayubu', 'attrs' => []]);
        Performer::factory()->create(['source_slug' => 'warashi', 'external_id' => 'w', 'attrs' => ['extra' => ['filmography' => [$this->card(['code' => 'XYZ-001'])]]]]);

        $this->artisan('crawler:discover-performer-movies')
            ->expectsOutputToContain('javdatabase: 1 performers, 1 movie cards, 1 new movies')
            ->expectsOutputToContain('javlibrary: 1 performers, 0 movie cards, 0 new movies')
            ->assertSuccessful();

        self::assertSame(['ABC123'], Movie::query()->pluck('code_normalized')->all());
        self::assertEqualsCanonicalizing(['https://www.javdatabase.com/idols/someone/?ipage=2', self::JAVLIBRARY_MOVIES], CrawlQueue::query()->pluck('url')->all());
        self::assertSame([], $this->requestedUrls());

        $this->artisan('crawler:discover-performer-movies --source=javdatabase')->expectsOutputToContain('javdatabase: 1 performers, 1 movie cards, 0 new movies')->assertSuccessful();
        $this->artisan('crawler:discover-performer-movies --source=warashi')->expectsOutputToContain('Source [warashi] does not discover movies from performer pages.')->assertFailed();
        self::assertSame(1, Movie::query()->count());
    }

    private function discovery(): PerformerMovieDiscovery
    {
        return app(PerformerMovieDiscovery::class);
    }

    /** @param array<string, mixed> $changes @return array<string, mixed> */
    private function card(array $changes = []): array
    {
        return [...['code' => 'ABC-123', 'url' => 'https://www.javdatabase.com/movies/abc-123/', 'title' => 'A title', 'date' => '2026-01-02', 'maker' => 'A maker'], ...$changes];
    }

    private function crawl(string $slug, string $url, string $kind, string $fixture): CrawlQueue
    {
        $row = $this->claimedRow($slug, $url, $kind);
        $body = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/crawlerx/' . $slug . '/' . $fixture);
        $this->respondWith(strtok($url, '?') . '*', TestResponse::make(200, ['Content-Type' => 'text/html; charset=utf-8'], $body));
        $this->dispatchFor($row);

        return $row->refresh();
    }
}

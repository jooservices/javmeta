<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieMedia;
use App\Models\MovieObservation;
use App\Models\MoviePerformer;
use App\Models\Source;
use App\Services\Crawl\ListedMovieStore;
use App\Services\Crawler\CrawlerxClient;
use Illuminate\Support\Facades\DB;
use JOOservices\Client\Testing\TestResponse;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use RuntimeException;
use Tests\Feature\Contract\CrawlerxContractTestCase;

/** A listing that shows the fields of a movie stores the movie at once; its detail page stays queued for what the listing lacks. */
final class ListedMovieStoreTest extends CrawlerxContractTestCase
{
    private const LISTING = 'https://av-wiki.net/wp-json/wp/v2/posts?per_page=20&page=1&_embed=1';

    private const NEXT = 'https://av-wiki.net/wp-json/wp/v2/posts?per_page=20&page=2&_embed=1';

    private const DETAIL = 'https://av-wiki.net/200gana-3482/';

    private const COVER = 'https://image.mgstage.com/images/nanpatv/200gana/3482/pb_p_200gana-3482.jpg';

    public function test_one_listing_request_stores_its_movies_and_leaves_the_detail_pages_queued(): void
    {
        $source = $this->source('avwiki');
        $source->forceFill(['gap_seconds_min' => 4, 'gap_seconds_default' => 8, 'gap_seconds_max' => 60, 'gap_seconds_current' => 24])->save();

        $row = $this->crawlListing($this->posts('listing-page1.json'));

        self::assertSame(CrawlQueue::STATUS_DONE, $row->status, (string) $row->last_error);
        self::assertSame([self::LISTING], $this->requestedUrls());
        self::assertSame(22.0, (float) Source::query()->findOrFail('avwiki')->gap_seconds_current, 'One request lowers the gap once (10 percent of 24 - 4), not once per movie.');
        $movie = Movie::query()->where('code_normalized', 'SNOS484')->firstOrFail();
        self::assertStringStartsWith('新入社員の打ち上げ後', (string) $movie->title_jp);
        self::assertSame('2026-11-06', $movie->release_date?->format('Y-m-d'));
        self::assertSame(['エスワン ナンバーワンスタイル', 'S1 NO.1 STYLE'], [$movie->maker, $movie->label]);
        self::assertSame(2, MoviePerformer::query()->where('movie_id', $movie->id)->count(), 'Performers nobody has stored yet are stored with their names.');
        self::assertSame(2, Movie::query()->count());
        self::assertSame([CrawlQueue::STATUS_PENDING], CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->pluck('status')->unique()->all());
        self::assertSame(2, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
        $this->assertDatabaseHas('crawl_queue', ['url' => self::NEXT, 'status' => CrawlQueue::STATUS_PENDING]);
        self::assertSame(0, MovieObservation::query()->whereNull('value')->count(), 'A listing says nothing about the fields it does not show.');
        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'avwiki', 'kind' => 'listed_movies_stored']);
    }

    public function test_the_detail_page_still_fills_the_cover_and_the_gallery_afterwards(): void
    {
        $this->source('avwiki');
        $this->crawlListing($this->posts('detail-200gana-3482.json'));
        $movie = Movie::query()->where('code_normalized', '200GANA3482')->firstOrFail();
        self::assertNull($movie->cover_url);
        $fields = $this->fields($movie);

        $this->artisan('crawler:recrawl-incomplete')->assertSuccessful();
        $this->crawlDetail();

        $movie->refresh();
        self::assertSame(self::COVER, $movie->cover_url);
        self::assertSame(1, MovieMedia::query()->where('movie_id', $movie->id)->where('kind', MovieMedia::KIND_GALLERY)->count());
        self::assertEquals($fields, $this->fields($movie));
        self::assertFalse((bool) $movie->needs_review);
        self::assertSame(1, Movie::query()->count());
    }

    public function test_a_movie_the_detail_page_already_described_is_not_written_again(): void
    {
        $this->source('avwiki');
        $list = $this->parsed($this->posts('detail-200gana-3482.json'));
        $this->crawlDetail();
        $before = $this->tables();
        $writes = [];
        DB::listen(static function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $result = app(ListedMovieStore::class)->store('avwiki', $list);

        self::assertSame(['new' => 0, 'known' => 1, 'skipped' => 0, 'failed' => 0], $result);
        self::assertSame([], array_values(array_filter($writes, static fn(string $sql): bool => ! str_contains($sql, 'movie_performers'))));
        self::assertEquals($before, $this->tables());
        self::assertSame(self::COVER, Movie::query()->sole()->cover_url);
    }

    public function test_a_bad_item_loses_neither_the_page_nor_the_other_movies_nor_the_next_link(): void
    {
        $this->source('avwiki');
        $posts = $this->posts('listing-page1.json');
        $withoutCode = $posts[0];
        $withoutCode['id'] = 7;
        $withoutCode['link'] = 'https://av-wiki.net/no-code/';
        $withoutCode['content']['rendered'] = '<p>まとめ</p>';
        Movie::creating(static function (Movie $movie): void {
            throw_if($movie->code_normalized === 'SNOS486', new RuntimeException('disk full'));
        });

        $row = $this->crawlListing([$withoutCode, ...$posts]);

        self::assertSame(CrawlQueue::STATUS_DONE, $row->status);
        self::assertSame(['SNOS484'], Movie::query()->pluck('code_normalized')->all());
        self::assertSame(3, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->where('status', CrawlQueue::STATUS_PENDING)->count());
        $this->assertDatabaseHas('crawl_queue', ['url' => self::NEXT, 'status' => CrawlQueue::STATUS_PENDING]);
        $event = DB::table('crawl_events')->where('kind', 'listed_movies_stored')->sole();
        self::assertEquals(['new' => 1, 'known' => 0, 'skipped' => 1, 'failed' => 1], json_decode((string) $event->detail, true));
    }

    public function test_the_page_is_finished_before_its_movies_are_stored_so_that_a_killed_worker_never_requests_it_again(): void
    {
        $this->source('avwiki');
        $status = null;
        Movie::creating(static function () use (&$status): void {
            $status ??= CrawlQueue::query()->where('url', self::LISTING)->value('status') . ' ' . CrawlQueue::query()->where('url', self::NEXT)->value('status');
        });

        $this->crawlListing($this->posts('listing-page1.json'));

        self::assertSame('done pending', $status);
    }

    public function test_a_detail_page_a_worker_has_claimed_keeps_its_claim(): void
    {
        $this->source('avwiki');
        $claimed = $this->claimedRow('avwiki', self::DETAIL, CrawlQueue::KIND_DETAIL);
        $claimed->forceFill(['locked_by' => 'worker', 'started_at' => now()])->save();

        $this->crawlListing($this->posts('detail-200gana-3482.json'));

        $claimed->refresh();
        self::assertSame([CrawlQueue::STATUS_CLAIMED, 'worker'], [$claimed->status, $claimed->locked_by]);
        self::assertSame(1, Movie::query()->count());
    }

    public function test_only_the_sources_with_proved_cards_store_listed_movies_and_other_sources_are_left_alone(): void
    {
        /** @var array<string, array<string, mixed>> $sources */
        $sources = config('javmeta_sources.sources');
        self::assertSame(['javdatabase', 'caribbeancom', 'caribbeancompr', 'avwiki'], array_keys(array_filter($sources, static fn(array $source): bool => ($source['store_listed_movies'] ?? false) === true)));

        config()->set('javmeta_sources.sources.avwiki.store_listed_movies', false);
        $this->source('avwiki');
        $this->crawlListing($this->posts('listing-page1.json'));

        self::assertSame(0, Movie::query()->count());
        self::assertSame(2, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
        $this->assertDatabaseMissing('crawl_events', ['kind' => 'listed_movies_stored']);
    }

    /** @param list<array<string, mixed>> $posts */
    private function crawlListing(array $posts): CrawlQueue
    {
        $this->respondWithPosts($posts);
        $row = $this->claimedRow('avwiki', self::LISTING, CrawlQueue::KIND_LISTING);
        $this->dispatchFor($row);

        return $row->refresh();
    }

    private function crawlDetail(): void
    {
        $this->respondWithFixture(self::DETAIL, $this->fixture('detail-200gana-3482.html'));
        $row = CrawlQueue::query()->where('url', self::DETAIL)->first() ?? $this->claimedRow('avwiki', self::DETAIL, CrawlQueue::KIND_DETAIL);
        self::assertContains($row->status, [CrawlQueue::STATUS_PENDING, CrawlQueue::STATUS_CLAIMED]);
        $row->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
        $this->dispatchFor($row);
        self::assertSame(CrawlQueue::STATUS_DONE, $row->refresh()->status, (string) $row->last_error);
    }

    /** @param list<array<string, mixed>> $posts */
    private function parsed(array $posts): CrawlListResultDto
    {
        $this->respondWithPosts($posts);
        $list = app(CrawlerxClient::class)->fetchListing('avwiki', self::LISTING)->list;
        self::assertInstanceOf(CrawlListResultDto::class, $list);

        return $list;
    }

    /** @param list<array<string, mixed>> $posts */
    private function respondWithPosts(array $posts): void
    {
        $this->respondWith(self::LISTING, TestResponse::make(200, ['Content-Type' => 'application/json', 'X-WP-Total' => '40', 'X-WP-TotalPages' => '2'], (string) json_encode($posts)));
    }

    /** @return list<array<string, mixed>> */
    private function posts(string $fixture): array
    {
        return json_decode((string) file_get_contents($this->fixture($fixture)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/crawlerx/avwiki/' . $name;
    }

    /** @return array<string, mixed> */
    private function fields(Movie $movie): array
    {
        return $movie->only(['title_jp', 'title_en', 'release_date', 'maker', 'label', 'series', 'runtime_minutes']);
    }

    /** @return array<string, mixed> */
    private function tables(): array
    {
        return array_map(
            static fn(string $table): array => DB::table($table)->get()->all(),
            ['movies', 'movie_codes', 'movie_observations', 'movie_performers', 'movie_media', 'movie_genres', 'performers', 'performer_sources'],
        );
    }
}

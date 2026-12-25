<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\CrawlErrorCode;
use App\Jobs\FetchListingJob;
use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieCode;
use App\Models\MovieMedia;
use App\Models\Source;
use App\Services\Crawler\CrawlerxClient;
use App\Services\Crawler\CrawlerxFetchResult;
use App\Services\Persist\GalleryPersister;
use App\Services\Crawl\CardDraftBuilder;
use App\Services\Persist\MoviePersister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use JOOservices\CrawlerX\Dto\CrawlItemResultDto;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use JOOservices\CrawlerX\Dto\CrawlPaginationDto;
use JOOservices\CrawlerX\Dto\Entity\GalleryDto;
use JOOservices\CrawlerX\Dto\Entity\PhotoDto;
use JOOservices\CrawlerX\Dto\Entity\MovieDto;
use Tests\Support\FakeCrawlerxClient;
use Tests\TestCase;

final class FetchListingJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_javdatabase_listing_stores_cards_without_queuing_movie_details(): void
    {
        self::assertSame(['https://www.javdatabase.com/movies/'], config('javmeta_sources.sources.javdatabase.movie_listing_urls'));
        self::assertTrue(config('javmeta_sources.sources.javdatabase.store_listed_movies'));
        self::assertTrue(config('javmeta_sources.sources.javdatabase.listing_items_terminal'));
        $source = $this->source('javdatabase');
        $row = $this->listingRow($source);
        $url = 'https://www.javdatabase.com/movies/example-title/';

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://www.javdatabase.com/movies/',
            page: 1,
            entityType: 'movie',
            items: [new CrawlItemResultDto(url: $url, entityType: 'movie', meta: ['movie' => ['external_id' => 'example-title', 'code' => 'ABC-123', 'title' => 'Example title', 'cover_url' => 'https://img.test/thumb.jpg']])],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: 2, nextPage: 2, nextUrl: 'https://www.javdatabase.com/movies/?page=2', hasNextPage: true),
        )));

        FetchListingJob::dispatch($row->id);

        self::assertSame(0, CrawlQueue::query()->where('source_slug', 'javdatabase')->where('kind', CrawlQueue::KIND_DETAIL)->count());
        self::assertNull(app(\App\Services\Crawl\CrawlQueueService::class)->claimNext('test-worker', CrawlQueue::KIND_DETAIL));
        self::assertSame('https://img.test/thumb.jpg', Movie::query()->where('code_normalized', 'ABC123')->sole()->cover_thumb_url);
        $event = CrawlEvent::query()->where('source_slug', 'javdatabase')->where('kind', 'listing_parsed')->sole();
        self::assertSame(1, $event->detail['new_items']);
    }

    public function test_javdatabase_counts_a_movie_from_another_source_as_new_for_its_own_pass_without_overwriting_it(): void
    {
        $this->source('onejav');
        $draft = app(CardDraftBuilder::class)->build('onejav', MovieDto::fromParsed('other-id', 'Original title', ['code' => 'ABC-123']), 'https://onejav.com/torrent/abc123');
        self::assertNotNull($draft);
        app(MoviePersister::class)->persistCard($draft);
        $originalTitle = Movie::query()->where('code_normalized', 'ABC123')->sole()->title_jp;

        $source = $this->source('javdatabase');
        $row = $this->listingRow($source);
        $url = 'https://www.javdatabase.com/movies/example-title/';
        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: $row->url,
            page: 1,
            entityType: 'movie',
            items: [new CrawlItemResultDto(url: $url, entityType: 'movie', meta: ['movie' => ['external_id' => 'example-title', 'code' => 'ABC-123', 'title' => 'Replacement title']])],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: null, nextUrl: null, hasNextPage: false),
        )));
        FetchListingJob::dispatch($row->id);

        self::assertSame($originalTitle, Movie::query()->where('code_normalized', 'ABC123')->sole()->title_jp);
        $event = CrawlEvent::query()->where('source_slug', 'javdatabase')->where('kind', 'listing_parsed')->sole();
        self::assertSame(1, $event->detail['new_items'], 'The movie exists globally but not in this source observation set.');
        self::assertSame(0, CrawlQueue::query()->where('source_slug', 'javdatabase')->where('kind', CrawlQueue::KIND_DETAIL)->count());
    }

    public function test_javdatabase_shallow_pass_ends_after_three_pages_known_to_this_source(): void
    {
        config(['javmeta_sources.defaults.loop.known_pages_limit' => 3]);
        $source = $this->source('javdatabase');
        $seed = 'https://www.javdatabase.com/movies/';
        $movieUrl = 'https://www.javdatabase.com/movies/example-title/';
        $row = CrawlQueue::factory()->create(['source_slug' => $source->slug, 'url' => $seed, 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_CLAIMED, 'max_attempts' => 3]);
        app(\App\Services\Crawl\ListingPassState::class)->startShallow($source->slug, $seed);

        for ($page = 1; $page <= 4; $page++) {
            $nextUrl = $seed . '?page=' . ($page + 1);
            $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
                url: (string) $row->url,
                page: $page,
                entityType: 'movie',
                items: [new CrawlItemResultDto(url: $movieUrl, entityType: 'movie', meta: ['movie' => ['external_id' => 'example-title', 'code' => 'ABC-123', 'title' => 'Example title']])],
                pagination: new CrawlPaginationDto(currentPage: $page, lastPage: null, nextPage: $page + 1, nextUrl: $nextUrl, hasNextPage: true),
            )));
            FetchListingJob::dispatch($row->id);
            if ($page < 4) {
                $row = CrawlQueue::query()->where('source_slug', $source->slug)->where('url', $nextUrl)->firstOrFail();
                $row->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
            }
        }

        $last = CrawlEvent::query()->where('source_slug', 'javdatabase')->where('kind', 'listing_parsed')->latest('id')->firstOrFail();
        self::assertSame(0, $last->detail['new_items']);
        self::assertSame('known_pages', $last->detail['ended']);
        self::assertDatabaseMissing('crawl_queue', ['source_slug' => 'javdatabase', 'url' => $seed . '?page=5']);
    }

    public function test_javdatabase_deep_pass_does_not_use_detail_queue_counts_to_stop_early(): void
    {
        $source = $this->source('javdatabase');
        $seed = 'https://www.javdatabase.com/movies/';
        $movieUrl = 'https://www.javdatabase.com/movies/example-title/';
        $row = CrawlQueue::factory()->create(['source_slug' => $source->slug, 'url' => $seed, 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_CLAIMED, 'max_attempts' => 3]);

        for ($page = 1; $page <= 51; $page++) {
            $nextUrl = $seed . '?page=' . ($page + 1);
            $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
                url: (string) $row->url,
                page: $page,
                entityType: 'movie',
                items: [new CrawlItemResultDto(url: $movieUrl, entityType: 'movie', meta: ['movie' => ['external_id' => 'example-title', 'code' => 'ABC-123', 'title' => 'Example title']])],
                pagination: new CrawlPaginationDto(currentPage: $page, lastPage: null, nextPage: $page + 1, nextUrl: $nextUrl, hasNextPage: true),
            )));
            FetchListingJob::dispatch($row->id);
            if ($page < 51) {
                $row = CrawlQueue::query()->where('source_slug', $source->slug)->where('url', $nextUrl)->firstOrFail();
                $row->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
            }
        }

        self::assertDatabaseHas('crawl_queue', ['source_slug' => 'javdatabase', 'url' => $seed . '?page=52', 'kind' => CrawlQueue::KIND_LISTING]);
        self::assertSame(0, CrawlQueue::query()->where('source_slug', 'javdatabase')->where('kind', CrawlQueue::KIND_DETAIL)->count());
    }

    public function test_success_enqueues_detail_and_next_listing_rows_and_marks_done(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://onejav.com/new',
            page: 1,
            entityType: 'movie',
            items: [
                $this->movieItem('https://onejav.com/torrent/ymds282', 'YMDS-282'),
                $this->movieItem('https://onejav.com/torrent/abc123', 'ABC-123'),
            ],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: 2, nextUrl: 'https://onejav.com/new?page=2', hasNextPage: true),
        )));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_queue', [
            'source_slug' => 'onejav',
            'url' => 'https://onejav.com/torrent/ymds282',
            'kind' => CrawlQueue::KIND_DETAIL,
            'status' => CrawlQueue::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'onejav', 'url' => 'https://onejav.com/torrent/abc123', 'kind' => CrawlQueue::KIND_DETAIL]);
        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'onejav', 'url' => 'https://onejav.com/new?page=2', 'kind' => CrawlQueue::KIND_LISTING]);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_DONE]);
        $this->assertSame(
            now()->addMinutes((int) config('javmeta_sources.defaults.loop.fresh_interval_minutes', 60))->getTimestamp(),
            $row->fresh()->next_attempt_at?->getTimestamp(),
        );
        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'onejav', 'kind' => 'listing_parsed']);
        $this->assertNotNull(Source::query()->find('onejav')?->last_success_at);
        self::assertNotNull($source->refresh()->last_success_at);
        self::assertLessThan(2.0, (float) $source->refresh()->gap_seconds_current);
    }

    public function test_recrawled_listing_does_not_requeue_a_known_detail_page(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);
        $detailUrl = 'https://onejav.com/torrent/abc123';
        $detail = CrawlQueue::factory()->create([
            'source_slug' => $source->slug,
            'url' => $detailUrl,
            'kind' => CrawlQueue::KIND_DETAIL,
            'status' => CrawlQueue::STATUS_DONE,
            'attempts' => 1,
        ]);

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://onejav.com/new',
            page: 1,
            entityType: 'movie',
            items: [$this->movieItem($detailUrl, 'ABC-123')],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: null, nextUrl: null, hasNextPage: false),
        )));

        FetchListingJob::dispatch($row->id);

        self::assertSame(CrawlQueue::STATUS_DONE, $detail->refresh()->status);
        self::assertSame(1, $detail->attempts);
        self::assertSame(1, CrawlQueue::query()->where('source_slug', $source->slug)->where('url', $detailUrl)->count());
    }

    public function test_success_enqueues_items_by_next_crawl_type_hint(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://onejav.com/new',
            page: 1,
            entityType: 'movie',
            items: [
                (new CrawlItemResultDto(
                    url: 'https://onejav.com/actress/',
                    entityType: 'performer',
                    meta: [],
                    nextCrawlType: 'performer_listing',
                )),
                $this->movieItem('https://onejav.com/torrent/ymds282', 'YMDS-282'),
            ],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: null, nextUrl: null, hasNextPage: false),
        )));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'onejav', 'url' => 'https://onejav.com/actress/', 'kind' => CrawlQueue::KIND_PERFORMER_LISTING]);
        $this->assertDatabaseHas('crawl_queue', ['source_slug' => 'onejav', 'url' => 'https://onejav.com/torrent/ymds282', 'kind' => CrawlQueue::KIND_DETAIL]);
    }

    public function test_gallery_listing_enqueues_gallery_items_and_next_listing_page(): void
    {
        self::assertSame(CrawlQueue::KIND_GALLERY, CrawlQueue::kindForNextCrawlType(null, 'gallery'));

        $source = $this->source('javphotos');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://jav.photos/free/',
            page: 1,
            entityType: 'gallery',
            items: [
                new CrawlItemResultDto(
                    url: 'https://jav.photos/gallery/ssis-001/',
                    entityType: 'gallery',
                    meta: ['gallery' => ['metadata' => ['movie_code' => 'SSIS-001']]],
                    nextCrawlType: 'gallery',
                ),
            ],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: 2, nextUrl: 'https://jav.photos/free/page/2/', hasNextPage: true),
        )));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_queue', [
            'source_slug' => 'javphotos',
            'url' => 'https://jav.photos/gallery/ssis-001/',
            'kind' => CrawlQueue::KIND_GALLERY,
            'status' => CrawlQueue::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('crawl_queue', [
            'source_slug' => 'javphotos',
            'url' => 'https://jav.photos/free/page/2/',
            'kind' => CrawlQueue::KIND_LISTING,
            'status' => CrawlQueue::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'javphotos', 'kind' => 'gallery_listing_parsed']);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_DONE]);
    }

    public function test_gallery_persister_attaches_media_using_metadata_movie_code(): void
    {
        $movie = Movie::factory()->create([
            'display_code' => 'SSIS-001',
            'code_normalized' => 'SSIS001',
        ]);
        MovieCode::factory()->create([
            'movie_id' => $movie->id,
            'code' => 'SSIS-001',
            'code_normalized' => 'SSIS001',
            'kind' => MovieCode::KIND_DVD,
            'source_slug' => 'javdb',
        ]);

        app(GalleryPersister::class)->persist(
            'javphotos',
            'https://jav.photos/gallery/unhelpful-title/',
            new GalleryDto(
                externalId: 'gallery-1',
                title: 'No usable title code here',
                performers: [],
                photos: [
                    new PhotoDto(
                        id: '1',
                        url: 'https://jav.photos/photo/1',
                        imageUrl: 'https://jav.photos/full/1.jpg',
                        thumbnailUrl: 'https://jav.photos/thumb/1.jpg',
                        position: 1,
                    ),
                ],
                metadata: ['movie_code' => 'ssis-1'],
            ),
        );

        $this->assertDatabaseHas('movie_media', [
            'movie_id' => $movie->id,
            'kind' => MovieMedia::KIND_GALLERY,
            'url' => 'https://jav.photos/full/1.jpg',
            'source_slug' => 'javphotos',
        ]);
    }

    public function test_blocked_failure_records_blocked_event_and_retries_after_a_delay(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::failure(CrawlerxClient::ERROR_BLOCKED, 'Blocked by site.'));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'onejav', 'kind' => CrawlEvent::KIND_BLOCKED]);
        $this->assertDatabaseHas('crawl_queue', [
            'id' => $row->id,
            'status' => CrawlQueue::STATUS_PENDING,
            'attempts' => 1,
            'last_error' => 'Blocked by site.',
            'error_code' => CrawlErrorCode::Blocked->value,
        ]);
        $this->assertDatabaseHas('sources', ['slug' => 'onejav', 'last_error' => 'Blocked by site.']);
        self::assertSame(1, $source->refresh()->consecutive_failures);
        self::assertSame(4.0, (float) $source->refresh()->gap_seconds_current);
    }

    public function test_challenge_failure_records_challenge_event(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::failure(CrawlerxClient::ERROR_CHALLENGE, 'Challenge wall detected.'));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'onejav', 'kind' => CrawlEvent::KIND_CHALLENGE]);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_PENDING, 'error_code' => CrawlErrorCode::Challenge->value]);
    }

    public function test_parse_failure_records_parse_drift_event(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::failure(CrawlerxClient::ERROR_PARSE_FAILED, 'Could not parse listing.'));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'onejav', 'kind' => CrawlEvent::KIND_PARSE_DRIFT]);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_FAILED, 'error_code' => CrawlErrorCode::ParseFailed->value]);
    }

    public function test_non_movie_listing_records_parse_drift_and_marks_row_done_without_detail_rows(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: 'https://onejav.com/actress/',
            page: 1,
            entityType: 'performer',
            items: [],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: null, nextUrl: null, hasNextPage: false),
        )));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'onejav', 'kind' => CrawlEvent::KIND_PARSE_DRIFT]);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_DONE]);
        $this->assertSame(0, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
    }

    public function test_unknown_source_slug_fails_row_without_touching_throttle_or_circuit(): void
    {
        $row = CrawlQueue::factory()->create([
            'source_slug' => 'ghost',
            'url' => 'https://ghost.test/new',
            'kind' => CrawlQueue::KIND_LISTING,
            'status' => CrawlQueue::STATUS_CLAIMED,
        ]);

        $this->fakeClient(CrawlerxFetchResult::failure(CrawlerxClient::ERROR_PARSE_FAILED, 'unused'));

        FetchListingJob::dispatch($row->id);

        $this->assertDatabaseHas('crawl_events', ['source_slug' => 'ghost', 'kind' => CrawlEvent::KIND_PARSE_DRIFT]);
        $this->assertDatabaseHas('crawl_queue', ['id' => $row->id, 'status' => CrawlQueue::STATUS_FAILED, 'error_code' => CrawlErrorCode::UnknownSource->value]);
        $this->assertDatabaseMissing('sources', ['slug' => 'ghost']);
    }

    public function test_dispatch_pushes_job_to_the_queue(): void
    {
        $source = $this->source('onejav');
        $row = $this->listingRow($source);

        Queue::fake();

        FetchListingJob::dispatch($row->id);

        Queue::assertPushedOn('listing', FetchListingJob::class);
    }

    public function test_a_flagged_source_queues_no_detail_row_for_an_item_without_a_product_code(): void
    {
        self::assertTrue(config('javmeta_sources.sources.javmenu.skip_codeless_items'));
        $row = $this->listingRow($this->source('javmenu'));
        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: $row->url,
            page: 1,
            entityType: 'movie',
            items: [
                new CrawlItemResultDto(url: 'https://javmenu.com/ABC-123', entityType: 'movie', meta: ['movie' => ['external_id' => 'ABC-123', 'code' => 'ABC-123']]),
                new CrawlItemResultDto(url: 'https://javmenu.com/JAVC-00000001', entityType: 'movie', meta: ['movie' => ['external_id' => 'JAVC-00000001', 'code' => null]]),
                new CrawlItemResultDto(url: 'https://javmenu.com/JAVC-00000002', entityType: 'movie', meta: ['movie' => ['external_id' => 'JAVC-00000002', 'code' => '']]),
            ],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: 2, nextPage: 2, nextUrl: 'https://onejav.com/new?page=2', hasNextPage: true),
        )));

        FetchListingJob::dispatch($row->id);

        self::assertSame(['https://javmenu.com/ABC-123'], CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->pluck('url')->all());
        $detail = CrawlEvent::query()->where('kind', 'listing_parsed')->sole()->detail;
        self::assertSame(2, $detail['skipped_codeless']);
        self::assertSame(3, $detail['items'], 'The event keeps counting every card of the page.');
        self::assertSame(1, $detail['new_items']);
        self::assertSame(1, CrawlQueue::query()->where('url', 'https://onejav.com/new?page=2')->count());
    }

    public function test_a_page_of_only_codeless_items_still_moves_on_to_its_next_page(): void
    {
        $row = $this->listingRow($this->source('javmenu'));
        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: $row->url,
            page: 1,
            entityType: 'movie',
            items: [new CrawlItemResultDto(url: 'https://javmenu.com/JAVC-00000001', entityType: 'movie', meta: ['movie' => ['code' => null]])],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: 2, nextPage: 2, nextUrl: 'https://onejav.com/new?page=2', hasNextPage: true),
        )));

        FetchListingJob::dispatch($row->id);

        self::assertSame(0, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
        self::assertSame(1, CrawlQueue::query()->where('url', 'https://onejav.com/new?page=2')->count());
        self::assertSame(1, CrawlEvent::query()->where('kind', 'listing_parsed')->sole()->detail['skipped_codeless']);
    }

    public function test_pages_of_only_codeless_items_do_not_end_a_shallow_pass_before_a_page_with_coded_movies(): void
    {
        config(['javmeta_sources.defaults.loop.known_pages_limit' => 3]);
        $source = $this->source('javmenu');
        $seed = 'https://javmenu.com/new';
        $row = CrawlQueue::factory()->create(['source_slug' => $source->slug, 'url' => $seed, 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_CLAIMED, 'max_attempts' => 3]);
        app(\App\Services\Crawl\ListingPassState::class)->startShallow($source->slug, $seed);

        for ($page = 1; $page <= 4; $page++) {
            $nextUrl = $seed . '?page=' . ($page + 1);
            $movie = $page === 4 ? ['code' => 'JAVC-4'] : ['code' => null];
            $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
                url: (string) $row->url,
                page: $page,
                entityType: 'movie',
                items: [new CrawlItemResultDto(url: 'https://javmenu.com/JAVC-0000000' . $page, entityType: 'movie', meta: ['movie' => $movie])],
                pagination: new CrawlPaginationDto(currentPage: $page, lastPage: null, nextPage: $page + 1, nextUrl: $nextUrl, hasNextPage: true),
            )));
            FetchListingJob::dispatch($row->id);
            if ($page < 4) {
                $row = CrawlQueue::query()->where('source_slug', $source->slug)->where('url', $nextUrl)->firstOrFail();
                $row->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
            }
        }

        $events = CrawlEvent::query()->where('source_slug', 'javmenu')->where('kind', 'listing_parsed')->orderBy('id')->get();
        self::assertCount(4, $events);
        foreach ($events->take(3) as $event) {
            self::assertSame(0, $event->detail['new_items'], 'A skipped page is not reported as new.');
            self::assertArrayNotHasKey('ended', $event->detail);
        }
        self::assertSame(1, $events[3]->detail['new_items']);
        self::assertDatabaseHas('crawl_queue', ['source_slug' => 'javmenu', 'url' => $seed . '?page=5']);
    }

    public function test_a_source_without_the_flag_still_queues_an_item_without_a_code(): void
    {
        $row = $this->listingRow($this->source('onejav'));
        $this->fakeClient(CrawlerxFetchResult::success(new CrawlListResultDto(
            url: $row->url,
            page: 1,
            entityType: 'movie',
            items: [new CrawlItemResultDto(url: 'https://onejav.com/torrent/x', entityType: 'movie', meta: ['movie' => ['code' => null]])],
            pagination: new CrawlPaginationDto(currentPage: 1, lastPage: null, nextPage: null, nextUrl: null, hasNextPage: false),
        )));

        FetchListingJob::dispatch($row->id);

        self::assertSame(1, CrawlQueue::query()->where('kind', CrawlQueue::KIND_DETAIL)->count());
        self::assertArrayNotHasKey('skipped_codeless', CrawlEvent::query()->where('kind', 'listing_parsed')->sole()->detail);
    }

    private function source(string $slug): Source
    {
        return Source::factory()->create([
            'slug' => $slug,
            'base_url' => 'https://onejav.com',
            'gap_seconds_default' => 2.0,
            'gap_seconds_min' => 0.5,
            'gap_seconds_max' => 15.0,
            'gap_seconds_current' => 2.0,
        ]);
    }

    private function listingRow(Source $source): CrawlQueue
    {
        return CrawlQueue::factory()->create([
            'source_slug' => $source->slug,
            'url' => 'https://onejav.com/new',
            'kind' => CrawlQueue::KIND_LISTING,
            'status' => CrawlQueue::STATUS_CLAIMED,
            'attempts' => 0,
            'max_attempts' => 3,
        ]);
    }

    private function movieItem(string $url, string $code): CrawlItemResultDto
    {
        return new CrawlItemResultDto(
            url: $url,
            entityType: 'movie',
            meta: ['movie' => ['external_id' => strtolower($code), 'title' => $code, 'code' => $code]],
        );
    }

    private function fakeClient(CrawlerxFetchResult $listing): void
    {
        $this->app->instance(
            CrawlerxClient::class,
            new FakeCrawlerxClient($listing, CrawlerxFetchResult::failure(CrawlerxClient::ERROR_PARSE_FAILED, 'unused')),
        );
    }
}

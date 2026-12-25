<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Crawl;

use App\Enums\CrawlErrorCode;
use App\Models\CrawlQueue;
use App\Models\Source;
use App\Services\Crawl\CrawlQueueService;
use App\Services\Crawl\ListingPageRecorder;
use App\Services\Crawl\ListingPassState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use JOOservices\CrawlerX\Dto\CrawlItemResultDto;
use JOOservices\CrawlerX\Dto\CrawlListResultDto;
use JOOservices\CrawlerX\Dto\CrawlPaginationDto;
use Tests\TestCase;

final class DeepListingPositionTest extends TestCase
{
    use RefreshDatabase;

    private const SEED = 'https://deep.test/list?page=1';

    private const DEEP_PAGE = 'https://deep.test/list?page=2025';

    private const NEXT_PAGE = 'https://deep.test/list?page=2026';

    private const NESTED = 'https://deep.test/category/1';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-25 02:56:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_failed_deep_page_is_retried_and_the_chain_continues_after_it_succeeds(): void
    {
        $source = $this->source();
        $this->donePage($source, self::SEED);
        $page = $this->failedPage($source, self::DEEP_PAGE, true);
        $service = new CrawlQueueService();

        self::assertSame(0, $service->retryFailedListingPages($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
        Carbon::setTestNow('2026-12-25 09:00:00');
        self::assertSame(1, $service->retryFailedListingPages($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
        self::assertSame(CrawlQueue::STATUS_PENDING, $page->refresh()->status);

        $detail = app(ListingPageRecorder::class)->record($page, $this->list());

        self::assertSame('deep', $detail['pass']);
        self::assertTrue(CrawlQueue::query()->where('url', self::NEXT_PAGE)->exists());
        self::assertTrue(app(ListingPassState::class)->carriesDeepPass($source->slug, self::NEXT_PAGE));
    }

    public function test_a_nested_listing_row_created_by_a_deep_pass_carries_the_deep_pass_and_holds_the_loop_when_it_fails(): void
    {
        $source = $this->source();
        $this->donePage($source, self::SEED);
        $page = $this->failedPage($source, self::DEEP_PAGE, true);

        app(ListingPageRecorder::class)->record($page, $this->list([$this->nestedListing()]));

        $nested = CrawlQueue::query()->where('url', self::NESTED)->firstOrFail();
        self::assertSame(CrawlQueue::KIND_LISTING, $nested->kind);
        self::assertTrue(app(ListingPassState::class)->carriesDeepPass($source->slug, self::NESTED));
        $nested->forceFill(['status' => CrawlQueue::STATUS_FAILED, 'error_code' => CrawlErrorCode::Network->value, 'last_failed_at' => now()])->save();
        $page->forceFill(['status' => CrawlQueue::STATUS_DONE])->save();

        self::assertFalse((new CrawlQueueService())->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
    }

    public function test_a_nested_listing_row_created_by_a_shallow_pass_does_not_carry_a_deep_pass(): void
    {
        $source = $this->source();
        $page = $this->failedPage($source, self::DEEP_PAGE, false);

        app(ListingPageRecorder::class)->record($page, $this->list([$this->nestedListing()]));

        self::assertFalse(app(ListingPassState::class)->carriesDeepPass($source->slug, self::NESTED));
    }

    public function test_the_loop_is_not_restarted_while_a_failed_deep_page_can_still_be_retried(): void
    {
        $source = $this->source();
        $seed = $this->donePage($source, self::SEED);
        $read = $this->donePage($source, 'https://deep.test/list?page=2024');
        $this->failedPage($source, self::DEEP_PAGE, true);

        $restarted = (new CrawlQueueService())->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]);

        self::assertFalse($restarted);
        self::assertSame(CrawlQueue::STATUS_DONE, $seed->refresh()->status);
        self::assertTrue(CrawlQueue::query()->whereKey($read->id)->exists());
    }

    public function test_the_loop_restarts_once_the_retries_of_the_failed_deep_page_are_used_up(): void
    {
        $source = $this->source();
        $this->donePage($source, self::SEED);
        $page = $this->failedPage($source, self::DEEP_PAGE, true);
        foreach (range(1, 5) as $unused) {
            app(ListingPassState::class)->countPageRetry($page->id);
        }

        self::assertTrue((new CrawlQueueService())->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
    }

    public function test_a_failed_page_outside_a_deep_pass_keeps_the_old_restart_behaviour(): void
    {
        $source = $this->source();
        $this->donePage($source, self::SEED);
        $this->failedPage($source, self::DEEP_PAGE, false);

        self::assertTrue((new CrawlQueueService())->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
    }

    public function test_a_failed_detail_row_does_not_hold_the_listing_loop(): void
    {
        $source = $this->source();
        $this->donePage($source, self::SEED);
        CrawlQueue::factory()->create([
            'source_slug' => $source->slug, 'url' => 'https://deep.test/movie/1', 'kind' => CrawlQueue::KIND_DETAIL,
            'status' => CrawlQueue::STATUS_FAILED, 'error_code' => CrawlErrorCode::Network->value, 'last_failed_at' => now(),
        ]);

        self::assertTrue((new CrawlQueueService())->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
    }

    private function source(): Source
    {
        return Source::factory()->create(['slug' => 'deep-site']);
    }

    private function donePage(Source $source, string $url): CrawlQueue
    {
        return CrawlQueue::factory()->create([
            'source_slug' => $source->slug, 'url' => $url, 'kind' => CrawlQueue::KIND_LISTING,
            'status' => CrawlQueue::STATUS_DONE, 'next_attempt_at' => null,
        ]);
    }

    private function failedPage(Source $source, string $url, bool $deep): CrawlQueue
    {
        $state = app(ListingPassState::class);
        if ($deep) {
            $state->handOver($source->slug, $url, ['deep' => true, 'pages' => 0, 'items' => 0, 'known' => 0, 'print' => '', 'repeats' => 0]);
        } else {
            $state->startShallow($source->slug, $url);
        }

        return CrawlQueue::factory()->create([
            'source_slug' => $source->slug, 'url' => $url, 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_FAILED,
            'error_code' => CrawlErrorCode::Network->value, 'last_error' => 'All fetch methods exhausted', 'last_failed_at' => now(),
            'retry_round' => 3, 'next_attempt_at' => null,
        ]);
    }

    private function nestedListing(): CrawlItemResultDto
    {
        return new CrawlItemResultDto(url: self::NESTED, entityType: 'movie', nextCrawlType: 'listing', meta: []);
    }

    /** @param list<CrawlItemResultDto>|null $items */
    private function list(?array $items = null): CrawlListResultDto
    {
        return new CrawlListResultDto(
            url: self::DEEP_PAGE,
            page: 2025,
            entityType: 'movie',
            items: $items ?? [new CrawlItemResultDto(url: 'https://deep.test/movie/9', entityType: 'movie', meta: [])],
            pagination: new CrawlPaginationDto(currentPage: 2025, lastPage: null, nextPage: 2026, nextUrl: self::NEXT_PAGE, hasNextPage: true),
        );
    }
}

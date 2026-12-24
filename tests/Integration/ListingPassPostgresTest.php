<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\CrawlQueue;
use App\Models\Source;
use App\Services\Crawl\CrawlQueueService;
use Illuminate\Support\Facades\DB;

final class ListingPassPostgresTest extends IntegrationTestCase
{
    private const SEED = 'https://listing.test/';

    public function test_a_long_finished_listing_is_removed_in_chunks_and_starts_again(): void
    {
        $source = Source::factory()->create(['slug' => 'listing-pass']);
        CrawlQueue::factory()->create(['source_slug' => $source->slug, 'url' => self::SEED, 'kind' => CrawlQueue::KIND_PERFORMER_LISTING, 'status' => CrawlQueue::STATUS_DONE]);
        CrawlQueue::factory()->create(['source_slug' => $source->slug, 'url' => self::SEED . 'actress', 'kind' => CrawlQueue::KIND_PERFORMER_DETAIL, 'status' => CrawlQueue::STATUS_DONE]);
        DB::statement("INSERT INTO crawl_queue (source_slug, url, kind, status) SELECT ?, ? || n, 'performer_listing', 'done' FROM generate_series(2, 11002) AS n", [$source->slug, self::SEED . '?page=']);

        self::assertTrue(app(CrawlQueueService::class)->restartListingLoopIfFinished($source->slug, CrawlQueue::KIND_PERFORMER_LISTING, [self::SEED]));

        self::assertSame(
            ['performer_detail' => 'done', 'performer_listing' => 'pending'],
            CrawlQueue::query()->where('source_slug', $source->slug)->orderBy('kind')->pluck('status', 'kind')->all(),
        );
        self::assertSame(2, CrawlQueue::query()->where('source_slug', $source->slug)->count());
    }

    public function test_a_failed_page_returns_to_the_normal_lane_and_can_be_claimed(): void
    {
        $source = Source::factory()->create(['slug' => 'listing-retry', 'enabled' => true, 'gap_seconds_current' => 1]);
        $page = CrawlQueue::factory()->create([
            'source_slug' => $source->slug, 'url' => self::SEED . '?page=2', 'kind' => CrawlQueue::KIND_LISTING, 'status' => CrawlQueue::STATUS_FAILED,
            'error_code' => 'parse_failed', 'last_error' => 'Broken.', 'last_failed_at' => now()->subMonth(), 'retry_round' => 3, 'claimed_lane' => 'retry',
        ]);
        $service = app(CrawlQueueService::class);

        self::assertSame(1, $service->retryFailedListingPages($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));
        self::assertSame(0, $service->retryFailedListingPages($source->slug, CrawlQueue::KIND_LISTING, [self::SEED]));

        $this->travel(5)->seconds();
        $claimed = $service->claimNext('worker', CrawlQueue::KIND_LISTING, [], 'direct');
        self::assertSame($page->id, $claimed?->id);
        self::assertSame(0, $claimed?->retry_round);
    }
}

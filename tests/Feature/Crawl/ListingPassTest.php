<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Jobs\FetchListingJob;
use App\Jobs\FetchPerformerListingJob;
use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use App\Services\Crawl\ListingPassState;
use App\Services\Crawler\CrawlerxClient;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ScriptedListingClient;
use Tests\TestCase;

/** Whole listing passes: the seed command and the listing jobs against a scripted site. */
final class ListingPassTest extends TestCase
{
    use RefreshDatabase;

    private const MOVIES = ['onejav', CrawlQueue::KIND_LISTING, 'https://onejav.com/new', 'movie'];

    private const PERFORMERS = ['minnanoav', CrawlQueue::KIND_PERFORMER_LISTING, 'https://www.minnano-av.com/actress_list.php', 'performer'];

    private const GALLERIES = ['javphotos', CrawlQueue::KIND_LISTING, 'https://jav.photos/free/', 'gallery'];

    private string $source;

    private string $kind;

    private string $seedUrl;

    private ScriptedListingClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01T00:00:00Z');
        config([
            'javmeta_sources.defaults.loop.fresh_interval_minutes' => 60,
            'javmeta_sources.defaults.loop.pause_seconds' => 300,
            'javmeta_sources.defaults.loop.known_pages_limit' => 3,
            'javmeta_sources.defaults.loop.deep_pass_interval_days' => 14,
            'javmeta_sources.defaults.loop.repeated_pages_limit' => 5,
            'javmeta_sources.defaults.loop.failed_page_retry_hours' => 6,
            'javmeta_sources.defaults.loop.failed_page_retries' => 2,
        ]);
        $this->artisan('crawler:sync-sources')->assertSuccessful();
    }

    /** @return array<string, array{array{string, string, string, string}}> */
    public static function listings(): array
    {
        return ['movies' => [self::MOVIES], 'performers' => [self::PERFORMERS], 'galleries' => [self::GALLERIES]];
    }

    /** @param array{string, string, string, string} $listing */
    #[DataProvider('listings')]
    public function test_a_failed_page_is_retried_after_a_pause_and_the_pages_behind_it_are_read(array $listing): void
    {
        $broken = true;
        $this->site($listing, function (int $page) use (&$broken): ?array {
            return $page === 2 && $broken ? null : ['items' => ['p' . $page], 'next' => $page < 5];
        });
        $this->crawl();
        self::assertSame([1, 2], $this->client->pages);
        self::assertSame(CrawlQueue::STATUS_FAILED, $this->page(2)?->status);

        $broken = false;
        $this->travel(5)->hours();
        $this->crawl();
        self::assertSame(CrawlQueue::STATUS_FAILED, $this->page(2)?->status, 'The pause is not over yet.');

        $this->travel(1)->hours();
        $this->client->pages = [];
        $this->crawl();
        self::assertSame([1, 2, 3, 4, 5], collect($this->client->pages)->unique()->sort()->values()->all());
        $this->assertDatabaseHas('crawl_queue', ['url' => 'https://items.test/p5']);
    }

    public function test_a_page_that_was_stuck_before_the_upgrade_resumes_at_the_first_seed_run(): void
    {
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 4]);
        $this->row(1, CrawlQueue::STATUS_DONE);
        $this->row(2, CrawlQueue::STATUS_FAILED, ['last_failed_at' => now()->subMonths(2), 'error_code' => 'timeout', 'last_error' => 'x', 'retry_round' => 3]);

        $this->crawl();

        self::assertContains(4, $this->client->pages);
    }

    public function test_a_dead_page_is_retried_a_bounded_number_of_times_with_growing_pauses(): void
    {
        $this->site(self::MOVIES, static fn(int $page): ?array => $page === 2 ? null : ['items' => ['p1'], 'next' => true]);
        $at = [];
        for ($hour = 0; $hour < 24 * 10; $hour++) {
            $this->client->pages = [];
            $this->crawl();
            if (in_array(2, $this->client->pages, true)) {
                $at[] = $hour;
            }
            $this->travel(1)->hours();
        }

        self::assertSame([0, 6, 18], $at, 'First read, then 6 and 12 hours later, then given up.');
    }

    public function test_a_given_up_page_gets_new_retries_from_the_next_deep_pass(): void
    {
        $broken = true;
        $this->site(self::MOVIES, static function (int $page) use (&$broken): ?array {
            return $page === 2 && $broken ? null : ['items' => ['p' . $page], 'next' => $page < 4];
        });
        for ($day = 0; $day < 10; $day++) {
            $this->crawl();
            $this->travel(1)->days();
        }
        $broken = false;
        $this->crawl();
        self::assertSame(CrawlQueue::STATUS_FAILED, $this->page(2)?->status);

        $this->travel(5)->days();
        $this->crawl();
        $this->crawl();

        self::assertContains(4, $this->client->pages);
    }

    public function test_a_blocked_ssrf_page_is_left_to_the_operator(): void
    {
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p1'], 'next' => true]);
        $this->row(1, CrawlQueue::STATUS_DONE);
        $this->row(2, CrawlQueue::STATUS_FAILED, ['last_failed_at' => now()->subYear(), 'error_code' => 'ssrf_blocked', 'last_error' => 'x']);

        $this->crawl();

        self::assertSame(CrawlQueue::STATUS_FAILED, $this->page(2)?->status);
    }

    public function test_page_retries_can_be_switched_off(): void
    {
        config(['javmeta_sources.defaults.loop.failed_page_retries' => 0]);
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p1'], 'next' => true]);
        $this->row(1, CrawlQueue::STATUS_DONE);
        $this->row(2, CrawlQueue::STATUS_FAILED, ['last_failed_at' => now()->subYear(), 'error_code' => 'timeout', 'last_error' => 'x']);

        $this->crawl();

        self::assertSame(CrawlQueue::STATUS_FAILED, $this->page(2)?->status);
    }

    /** @param array{string, string, string, string} $listing */
    #[DataProvider('listings')]
    public function test_a_pass_with_nothing_new_ends_early_and_waits_for_the_freshness_interval(array $listing): void
    {
        $this->site($listing, static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 20]);
        $this->crawl();
        self::assertSame(range(1, 20), $this->client->pages, 'The first pass reads everything.');

        $this->travel(5)->minutes();
        $this->client->pages = [];
        $this->crawl();
        self::assertSame([1, 2, 3], $this->client->pages);
        self::assertSame('known_pages', CrawlEvent::query()->where('source_slug', $this->source)->latest('id')->where('kind', 'like', '%listing_parsed')->first()?->detail['ended'] ?? null);

        $this->client->pages = [];
        for ($minute = 0; $minute < 50; $minute += 5) {
            $this->travel(5)->minutes();
            $this->crawl();
        }
        self::assertSame([], $this->client->pages, 'A pass that found nothing is not repeated after the short pause.');

        $this->travel(10)->minutes();
        $this->crawl();
        self::assertSame([1, 2, 3], $this->client->pages);
    }

    public function test_a_pass_continues_behind_known_pages_while_it_finds_new_items(): void
    {
        $added = [];
        $this->site(self::MOVIES, static function (int $page) use (&$added): array {
            return ['items' => ['p' . $page, ...(in_array($page, $added, true) ? ['new' . $page] : [])], 'next' => $page < 20];
        });
        $this->crawl();
        $added = [3, 5];
        $this->travel(61)->minutes();
        $this->client->pages = [];
        $this->crawl();

        self::assertSame(range(1, 8), $this->client->pages, 'Known items shown first do not hide page 3; three known pages follow page 5.');
        $this->assertDatabaseHas('crawl_queue', ['url' => 'https://items.test/new5']);
    }

    public function test_a_deep_pass_reads_every_page_again_after_its_interval(): void
    {
        $missed = [];
        $this->site(self::MOVIES, static function (int $page) use (&$missed): array {
            return ['items' => ['p' . $page, ...($page === 15 ? $missed : [])], 'next' => $page < 20];
        });
        $this->crawl();
        $missed = ['late'];
        $this->travel(13)->days();
        $this->crawl();
        $this->assertDatabaseMissing('crawl_queue', ['url' => 'https://items.test/late']);

        $this->travel(1)->days();
        $this->client->pages = [];
        $this->crawl();

        self::assertSame(range(1, 20), $this->client->pages);
        $this->assertDatabaseHas('crawl_queue', ['url' => 'https://items.test/late']);
    }

    public function test_the_refresh_of_page_one_does_not_replace_a_deep_pass_that_is_still_running(): void
    {
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 12]);
        $this->artisan('crawler:seed', ['--source' => $this->source])->assertSuccessful();
        foreach (range(1, 6) as $ignored) {
            $this->travel(5)->minutes();
            $this->runDuePage();
        }
        $this->travel(61)->minutes();
        $this->crawl();

        self::assertContains(12, $this->client->pages);
    }

    public function test_new_items_push_known_ones_to_a_page_this_loop_has_already_read(): void
    {
        $pushed = false;
        $this->site(self::MOVIES, static function (int $page) use (&$pushed): array {
            $new = $pushed && $page <= 2 ? ['new' . $page] : [];

            return ['items' => ['p' . $page, ...$new], 'next' => true];
        });
        $this->row(1, CrawlQueue::STATUS_DONE, ['next_attempt_at' => now()]);
        $this->row(2, CrawlQueue::STATUS_DONE);
        $this->row(9, CrawlQueue::STATUS_PENDING, ['next_attempt_at' => now()->addYear()]);
        $pushed = true;

        $this->crawl();

        $this->assertDatabaseHas('crawl_queue', ['url' => 'https://items.test/new2']);
    }

    /** @param array{string, string, string, string} $listing */
    #[DataProvider('listings')]
    public function test_endless_pagination_that_repeats_one_page_ends(array $listing): void
    {
        $this->site($listing, static fn(int $page): array => ['items' => ['p' . min($page, 10)], 'next' => true]);

        $this->crawl(200);

        self::assertSame(range(1, 15), $this->client->pages, 'Five repetitions of page 10.');
        self::assertNull($this->page(16));
    }

    public function test_endless_pagination_of_empty_pages_ends(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => ['items' => $page <= 10 ? ['p' . $page] : [], 'next' => true]);

        $this->crawl(200);

        self::assertSame(range(1, 16), $this->client->pages);
    }

    public function test_endless_pagination_that_mixes_known_items_ends(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => ['items' => ['p' . ($page <= 30 ? $page : $page * 7 % 30 + 1)], 'next' => true]);

        $this->crawl(200);

        self::assertSame(range(1, 66), $this->client->pages, '30 items are known, so 30 + 5 known items prove the repetition.');
    }

    public function test_the_endless_listing_of_an_upgraded_database_ends_and_its_pages_are_removed(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => ['items' => ['p' . ($page % 3)], 'next' => true]);
        foreach (['p0', 'p1', 'p2'] as $name) {
            CrawlQueue::factory()->create(['source_slug' => $this->source, 'url' => 'https://items.test/' . $name, 'kind' => CrawlQueue::KIND_PERFORMER_DETAIL, 'status' => CrawlQueue::STATUS_DONE]);
        }
        foreach (range(1, 40) as $page) {
            $this->row($page, CrawlQueue::STATUS_DONE, ['next_attempt_at' => now()->addMinutes(60)]);
        }
        $this->row(41, CrawlQueue::STATUS_PENDING);

        $this->crawl();
        self::assertSame(range(41, 49), $this->client->pages);

        $this->travel(61)->minutes();
        $this->client->pages = [];
        $this->crawl();
        self::assertSame([1, 2, 3], $this->client->pages);
        self::assertSame(3, CrawlQueue::query()->where('kind', $this->kind)->count());
    }

    public function test_known_pages_of_an_interrupted_first_pass_do_not_end_it(): void
    {
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 60]);
        // Thirty pages were read before the queue rows of the listing (and the cached state) were lost.
        foreach (range(1, 30) as $page) {
            CrawlQueue::factory()->create(['source_slug' => $this->source, 'url' => 'https://items.test/p' . $page, 'kind' => CrawlQueue::KIND_DETAIL, 'status' => CrawlQueue::STATUS_DONE]);
        }

        $this->crawl(200);

        self::assertSame(range(1, 60), $this->client->pages);
    }

    public function test_losing_the_cached_state_only_costs_a_deep_pass(): void
    {
        $this->site(self::MOVIES, static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 10]);
        $this->crawl();
        Cache::flush();
        $this->client->pages = [];
        $this->travel(61)->minutes();
        $this->crawl();

        self::assertSame(range(1, 10), $this->client->pages);
    }

    public function test_nested_listings_do_not_count_as_new_items_and_follow_the_pass_that_found_them(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => match (true) {
            $page === 1 => ['items' => ['index#page=2'], 'next' => false, 'type' => 'performer_listing'],
            default => ['items' => ['p1'], 'next' => false],
        });
        $this->crawl();
        $this->travel(5)->minutes();
        $this->client->pages = [];
        $this->crawl();
        self::assertNotSame([], $this->client->pages);

        $this->client->pages = [];
        $this->travel(30)->minutes();
        $this->crawl();
        self::assertSame([], $this->client->pages, 'The second pass found nothing new, although it queued the nested listing again.');
    }

    public function test_a_dead_page_one_does_not_block_the_passes_of_the_other_page_ones(): void
    {
        $this->site(self::MOVIES, static fn(int $page): ?array => $page === 100 ? null : ['items' => ['p' . $page], 'next' => $page < 20]);
        config(['javmeta_sources.sources.' . $this->source . '.movie_listing_urls' => [$this->seedUrl, $this->client->pageUrl(100)]]);
        $this->row(1, CrawlQueue::STATUS_DONE, ['next_attempt_at' => now()]);
        $this->row(100, CrawlQueue::STATUS_FAILED, ['last_failed_at' => now()->subMinutes(30), 'error_code' => 'parse_failed', 'last_error' => 'x']);

        for ($minute = 0; $minute < 60 * 24; $minute += 10) {
            $this->crawl();
            $this->travel(10)->minutes();
        }

        $reads = array_count_values($this->client->pages);
        self::assertArrayHasKey(20, $reads, 'The healthy listing gets its deep pass.');
        self::assertGreaterThan(20, $reads[2], 'Its later passes start as well.');
        self::assertLessThanOrEqual(25, max($reads), 'No page is read more than about once per freshness interval.');
    }

    public function test_a_deep_pass_carries_on_through_pages_a_shallow_pass_has_just_read(): void
    {
        $this->startDeepPassBehindShallowPages(static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 20]);

        $this->crawl();

        self::assertSame(range(1, 20), $this->client->pages);
    }

    public function test_a_deep_pass_through_finished_pages_ends_when_the_pagination_runs_in_a_circle(): void
    {
        $this->startDeepPassBehindShallowPages(static fn(int $page): array => ['items' => ['p' . $page], 'next' => $page < 20 ? true : 2]);

        $this->crawl(200);

        self::assertSame(range(1, 20), $this->client->pages, 'A page the deep pass has read is not opened again.');
    }

    public function test_a_deep_pass_reads_a_long_index_that_shows_only_nested_listings(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => $page < 100
            ? ['items' => ['index#page=' . (100 + $page)], 'next' => $page < 20, 'type' => CrawlQueue::KIND_PERFORMER_LISTING]
            : ['items' => ['q' . $page], 'next' => false]);

        $this->crawl(200);

        $this->assertDatabaseHas('crawl_queue', ['url' => 'https://items.test/q120']);
    }

    public function test_an_endless_index_that_repeats_its_nested_listings_in_turn_ends(): void
    {
        $this->site(self::PERFORMERS, static fn(int $page): array => $page < 1000
            ? ['items' => ['index#page=' . (1000 + $page % 3)], 'next' => true, 'type' => CrawlQueue::KIND_PERFORMER_LISTING]
            : ['items' => ['q' . $page], 'next' => false]);

        $this->crawl(200);

        self::assertNotNull($this->page(8));
        self::assertNull($this->page(9), 'Five pages without a listing that this pass had not queued.');
    }

    public function test_a_failed_page_one_is_not_read_again_before_the_freshness_interval(): void
    {
        $this->site(self::MOVIES, static fn(int $page): ?array => null);
        $this->crawl();
        for ($minute = 0; $minute < 50; $minute += 10) {
            $this->travel(10)->minutes();
            $this->crawl();
        }
        self::assertSame([1], $this->client->pages);

        $this->travel(10)->minutes();
        $this->crawl();
        self::assertSame([1, 1], $this->client->pages);
    }

    /**
     * Pages 2 to 4 were read by a shallow pass while page one waits for its deep pass.
     *
     * @param Closure(int): (array{items: list<string>, next: bool|int, type?: string}|null) $site
     */
    private function startDeepPassBehindShallowPages(Closure $site): void
    {
        $this->site(self::MOVIES, $site);
        foreach (range(1, 20) as $page) {
            CrawlQueue::factory()->create(['source_slug' => $this->source, 'url' => 'https://items.test/p' . $page, 'kind' => CrawlQueue::KIND_DETAIL, 'status' => CrawlQueue::STATUS_DONE]);
        }
        $this->row(1, CrawlQueue::STATUS_PENDING, ['next_attempt_at' => now()->addDay()]);
        $this->row(2, CrawlQueue::STATUS_PENDING);
        app(ListingPassState::class)->startShallow($this->source, $this->client->pageUrl(2));
        $this->crawl();
        self::assertSame([2, 3, 4], $this->client->pages);

        $this->client->pages = [];
        $this->travel(1)->days();
    }

    /**
     * @param array{string, string, string, string} $listing
     * @param Closure(int): (array{items: list<string>, next: bool|int, type?: string}|null) $site
     */
    private function site(array $listing, Closure $site): void
    {
        [$this->source, $this->kind, $this->seedUrl, $entityType] = $listing;
        $this->client = new ScriptedListingClient($this->seedUrl, $entityType, $site);
        $this->app->instance(CrawlerxClient::class, $this->client);
    }

    /** One run of the seed command, then every page that is due within six minutes is read at once: reading takes no test time. */
    private function crawl(int $maxPages = 80): void
    {
        $this->artisan('crawler:seed', ['--source' => $this->source])->assertSuccessful();
        while ($maxPages > 0 && $this->runDuePage()) {
            $maxPages--;
        }
    }

    private function runDuePage(): bool
    {
        $row = CrawlQueue::query()->where('kind', $this->kind)->where('source_slug', $this->source)
            ->where('status', CrawlQueue::STATUS_PENDING)
            ->where(static fn($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->addMinutes(6)))
            ->orderBy('id')->first();
        if (! $row instanceof CrawlQueue) {
            return false;
        }
        $row->forceFill(['status' => CrawlQueue::STATUS_CLAIMED])->save();
        $this->kind === CrawlQueue::KIND_LISTING ? FetchListingJob::dispatch($row->id) : FetchPerformerListingJob::dispatch($row->id);

        return true;
    }

    private function page(int $page): ?CrawlQueue
    {
        return CrawlQueue::query()->where('source_slug', $this->source)->where('url', $this->client->pageUrl($page))->first();
    }

    /** @param array<string, mixed> $values */
    private function row(int $page, string $status, array $values = []): void
    {
        CrawlQueue::factory()->create($values + ['source_slug' => $this->source, 'url' => $this->client->pageUrl($page), 'kind' => $this->kind, 'status' => $status, 'attempts' => 1, 'max_attempts' => 3]);
    }
}

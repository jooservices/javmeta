<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieSource;
use App\Services\Crawl\SourceCoverage;
use Illuminate\Support\Facades\DB;

/** JOOXCR-345 on real PostgreSQL and Mongo: the movie cards of a performer page, the incomplete recrawl and the days to complete. */
final class PerformerMovieDiscoveryPostgresTest extends IntegrationTestCase
{
    private const URL = 'https://www.javdatabase.com/idols/yua-mikami/';

    public function test_the_cards_are_stored_archived_reported_and_never_queued_for_a_detail_fetch(): void
    {
        $this->source('javdatabase');
        $row = $this->claimedRow('javdatabase', self::URL, CrawlQueue::KIND_PERFORMER_DETAIL);
        $this->respondWithFixture(self::URL, dirname(__DIR__) . '/Fixtures/crawlerx/javdatabase/detail_yua_mikami.html');

        $this->dispatchFor($row);
        $this->artisan('crawler:discover-performer-movies --source=javdatabase')
            ->expectsOutputToContain('javdatabase: 1 performers, 18 movie cards, 0 new movies')
            ->assertSuccessful();

        self::assertSame(CrawlQueue::STATUS_DONE, $row->refresh()->status, (string) $row->last_error);
        self::assertSame(18, Movie::query()->where('completeness_tier', 2)->count());
        self::assertSame(18, MovieSource::query()->where('site_slug', 'javdatabase')->count());
        self::assertSame(18, DB::table('movie_performers')->count());

        DB::table('movie_codes')->update(['crawled_at' => now()->subDays(30)]);
        $this->artisan('crawler:recrawl-incomplete')->assertSuccessful();
        self::assertSame([CrawlQueue::KIND_PERFORMER_DETAIL], CrawlQueue::query()->distinct()->pluck('kind')->all());

        DB::table('crawl_stats_hourly')->insert(['hour_at' => now()->startOfHour()->subHour(), 'source_slug' => 'javdatabase', 'lane' => 'browser', 'method' => 'http', 'attempts' => 6, 'ok' => 4]);
        $report = app(SourceCoverage::class)->report('javdatabase')[0];
        self::assertSame([1, 4, 0.25], [$report['rows_open'], $report['pages_per_day'], $report['days_to_complete']]);
    }
}

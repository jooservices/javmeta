<?php

declare(strict_types=1);

namespace Tests\Feature\Crawl;

use App\Console\Commands\Observability\PublishMetricsCommand;
use App\Models\CrawlQueue;
use App\Models\Movie;
use App\Models\MovieSource;
use App\Models\Source;
use App\Observability\MetricStreams;
use App\Services\Crawl\CatalogCoverage;
use App\Services\Crawl\SourceCatalogSize;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

final class CatalogCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.default', 'array');
        $this->travelTo(CarbonImmutable::parse('2026-12-23 05:30:00'));
        Source::factory()->create(['slug' => 'alpha', 'enabled' => true]);
        Source::factory()->create(['slug' => 'beta', 'enabled' => true]);
        Source::factory()->create(['slug' => 'off', 'enabled' => false]);
    }

    /** AC1 */
    public function test_unique_movies_and_source_records_are_two_different_counts(): void
    {
        $this->movies(3, ['alpha', 'beta']);
        $this->movies(2, ['alpha']);

        $snapshot = $this->refresh();

        self::assertSame(5, $snapshot['unique_movies'], 'One movie per canonical code.');
        self::assertSame(8, $snapshot['source_records'], 'A movie of two sources is two records.');
    }

    /** AC4 */
    public function test_a_measured_source_has_size_found_stored_full_percent_and_days_left(): void
    {
        $this->catalogSize('alpha', 100);
        $this->movies(30, ['alpha'], tier: 3);
        foreach (['done', 'pending', 'failed'] as $status) {
            CrawlQueue::factory()->create(['source_slug' => 'alpha', 'kind' => 'detail', 'status' => $status, 'url' => 'https://alpha.test/' . $status]);
        }
        CrawlQueue::factory()->create(['source_slug' => 'alpha', 'kind' => 'listing', 'status' => 'done', 'url' => 'https://alpha.test/list']);
        self::assertNull($this->row($this->refresh(), 'alpha')['days_to_complete'], 'One count gives no rate.');

        $this->travel(2)->days();
        $this->movies(10, ['alpha'], tier: 1);
        $row = $this->row($this->refresh(), 'alpha');

        self::assertSame(100, $row['catalog_size']);
        self::assertSame('site_count', $row['size_origin']);
        self::assertSame(3, $row['discovered']);
        self::assertSame(40, $row['stored']);
        self::assertSame(30, $row['enriched']);
        self::assertSame(40.0, $row['percent_complete']);
        self::assertSame(5.0, $row['stored_per_day']);
        self::assertSame(12, $row['days_to_complete'], '60 left at 5 a day.');
    }

    public function test_an_unknown_size_stays_unknown_everywhere(): void
    {
        $this->movies(40, ['beta']);

        $snapshot = $this->refresh();
        $row = $this->row($snapshot, 'beta');

        self::assertSame([null, 'unknown', null, null], [$row['catalog_size'], $row['size_origin'], $row['percent_complete'], $row['days_to_complete']]);
        self::assertNull($snapshot['expected_unique_estimate']);
        self::assertSame(2, $snapshot['sources_without_size']);
    }

    public function test_the_expected_unique_count_adds_only_the_share_no_other_source_has(): void
    {
        $this->catalogSize('alpha', 140);
        $this->movies(20, ['alpha', 'beta']);
        $this->movies(20, ['alpha']);

        $snapshot = $this->refresh();

        // 40 unique now; 100 records missing at alpha, half of its sampled codes are only there.
        self::assertSame(90, $snapshot['expected_unique_estimate']);
        self::assertSame(['beta' => 0.5], $this->row($snapshot, 'alpha')['shared_with']);
    }

    public function test_a_source_that_stores_nothing_has_no_completion_date_and_a_complete_one_needs_no_days(): void
    {
        $this->catalogSize('alpha', 50);
        $this->catalogSize('beta', 2);
        $this->movies(2, ['alpha', 'beta']);
        $this->refresh();
        $this->travel(3)->days();
        $snapshot = $this->refresh();

        self::assertNull($this->row($snapshot, 'alpha')['days_to_complete']);
        self::assertSame(0, $this->row($snapshot, 'beta')['days_to_complete']);
    }

    public function test_the_command_shows_the_stored_result_without_a_query_on_the_big_tables(): void
    {
        $this->artisan('crawler:catalog-coverage')->expectsOutputToContain('No result is stored yet')->assertFailed();
        $this->catalogSize('alpha', 100);
        $this->movies(40, ['alpha'], tier: 3);
        $this->artisan('crawler:catalog-coverage --refresh')->assertSuccessful();

        DB::enableQueryLog();
        $this->artisan('crawler:catalog-coverage')
            ->expectsTable(['Source', 'Catalogue size', 'Size from', 'Found', 'Stored', 'Full data', 'Complete', 'Days left', 'Only here (sample)', 'Shared most with (sample)'], [
                ['alpha', '100', 'site count, 2026-12-23', '0', '40', '40', '40.0%', 'unknown', '100% of 40', '-'],
                ['beta', 'unknown', 'unknown', '0', '0', '0', 'unknown', 'unknown', 'unknown', '-'],
            ])
            ->expectsOutputToContain('Unique movies: 40')
            ->expectsOutputToContain('Expected unique movies (estimate')
            ->assertSuccessful();
        self::assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), static fn(string $sql): bool => preg_match('/movies|movie_sources|crawl_queue/', $sql) === 1));
    }

    /** AC4: what the OpenObserve dashboard draws. */
    public function test_the_stored_result_is_published_and_an_unknown_figure_has_no_point(): void
    {
        self::assertSame([], $this->points());
        $this->catalogSize('alpha', 100);
        $this->movies(40, ['alpha'], tier: 3);
        $this->refresh();

        $points = $this->points();

        self::assertSame(40, $points['catalog_source_records']);
        self::assertSame(100, $points['catalog_expected_unique_estimate']);
        self::assertSame(100, $points['source_catalog_size:alpha']);
        self::assertSame(1, $points['source_catalog_size_known:alpha']);
        self::assertSame(0, $points['source_catalog_size_known:beta']);
        self::assertSame(40, $points['source_catalog_stored:alpha']);
        self::assertSame(40.0, $points['source_catalog_percent_complete:alpha']);
        self::assertArrayNotHasKey('source_catalog_size:beta', $points);
        self::assertArrayNotHasKey('source_catalog_percent_complete:beta', $points);
        self::assertArrayNotHasKey('source_catalog_days_to_complete:alpha', $points);

        $this->travel(1)->minutes();
        self::assertSame([], $this->points(), 'A daily result is not sent every minute.');
    }

    public function test_every_catalogue_metric_has_a_dashboard_panel(): void
    {
        $dashboard = (string) file_get_contents(base_path('deploy/observability/dashboards/data-growth.json'));
        foreach (['source_catalog_size', 'source_catalog_discovered', 'source_catalog_stored', 'source_catalog_enriched', 'source_catalog_percent_complete', 'source_catalog_days_to_complete', 'source_catalog_size_known', 'catalog_source_records', 'catalog_expected_unique_estimate'] as $name) {
            self::assertStringContainsString('"stream": "' . MetricStreams::NAMES[$name] . '"', $dashboard);
        }
    }

    /** @return array<string, float|int> */
    private function points(): array
    {
        /** @var list<array{name: string, value: float|int, labels?: array<string, string>}> $points */
        $points = (new ReflectionMethod(PublishMetricsCommand::class, 'catalogCoverageMetrics'))->invoke(app(PublishMetricsCommand::class));
        $names = array_flip(MetricStreams::NAMES);
        $values = [];
        foreach ($points as $point) {
            $values[$names[$point['name']] . (isset($point['labels']) ? ':' . $point['labels']['source_slug'] : '')] = $point['value'];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function refresh(): array
    {
        return app(CatalogCoverage::class)->refresh();
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function row(array $snapshot, string $slug): array
    {
        return array_column($snapshot['sources'], null, 'source')[$slug];
    }

    private function catalogSize(string $slug, int $total): void
    {
        $sizes = (array) Cache::get(SourceCatalogSize::CACHE_KEY, []);
        Cache::forever(SourceCatalogSize::CACHE_KEY, [...$sizes, $slug => ['total' => $total, 'url' => 'https://' . $slug . '.test', 'measured_at' => now()->toIso8601String()]]);
    }

    /** @param list<string> $slugs */
    private function movies(int $count, array $slugs, int $tier = 1): void
    {
        foreach (Movie::factory()->count($count)->create(['completeness_tier' => $tier]) as $movie) {
            foreach ($slugs as $slug) {
                MovieSource::query()->create(['movie_id' => $movie->id, 'site_slug' => $slug, 'mongo_id' => 'm' . $movie->id . $slug, 'source_url' => null, 'source_code' => 'C-' . $movie->id, 'crawled_at' => now()]);
            }
        }
    }
}

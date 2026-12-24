<?php

declare(strict_types=1);

namespace Tests\Integration\Api\V2;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\MoviePerformer;
use App\Models\Performer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** The v2 movie and performer lists and facets against real PostgreSQL read models. */
final class CatalogueListsTest extends PostgresApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createCatalogue();
    }

    private function createCatalogue(): void
    {
        $star = Performer::factory()->create(['name_romaji' => 'Aoi Test']);
        $other = Performer::factory()->create(['name_romaji' => 'Mio Sample']);
        $a = Movie::factory()->create(['display_code' => 'AAA-001', 'title_en' => 'First alpha', 'release_date' => '2025-03-01', 'maker' => 'Maker One']);
        $b = Movie::factory()->create(['display_code' => 'BBB-002', 'title_en' => 'Second beta', 'release_date' => '2025-04-01', 'maker' => 'Maker Two']);
        MoviePerformer::factory()->create(['movie_id' => $a->id, 'performer_id' => $star->id]);
        MoviePerformer::factory()->create(['movie_id' => $b->id, 'performer_id' => $star->id]);
        MoviePerformer::factory()->create(['movie_id' => $b->id, 'performer_id' => $other->id]);
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();
    }

    public function test_movies_are_listed_newest_first_with_their_cast_and_pagination(): void
    {
        $response = $this->getJson('/api/v2/movies?per_page=10')->assertOk();

        $response->assertJsonPath('meta.pagination.total', 2);
        self::assertSame(['BBB-002', 'AAA-001'], array_column($response->json('data'), 'code'));
        self::assertCount(2, $response->json('data.0.performers'));
    }

    public function test_the_text_filter_narrows_the_list_and_the_facet_counts_follow_the_same_filter(): void
    {
        $this->getJson('/api/v2/movies?q=alpha')->assertOk()->assertJsonPath('meta.pagination.total', 1);

        $facets = $this->getJson('/api/v2/movies/facets?maker=Maker%20One')->assertOk();
        $facets->assertJsonStructure(['data']);
    }

    public function test_performers_are_listed_and_filtered_by_the_movies_they_played_in(): void
    {
        $this->getJson('/api/v2/performers?per_page=10')->assertOk()->assertJsonPath('meta.pagination.total', 2);
        $this->getJson('/api/v2/performers?maker=Maker%20One')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/v2/performers/facets')->assertOk()->assertJsonStructure(['data']);
    }

    /** @return list<array{0: string}> */
    public static function facetFilters(): array
    {
        return [[''], ['has_magnet=1'], ['tier_min=3'], ['censored=uncensored&crawled_days=7'], ['runtime_min=60&released_from=2024'], ['released_to=2024&q=facet'], ['genre=Drama'], ['genre_not=Drama&maker=Maker%20One'], ['cup=D&has_performers=1'], ['source=alpha&series=S%201'], ['released_from=2050']];
    }

    #[DataProvider('facetFilters')]
    public function test_every_facet_option_counts_the_movies_the_list_shows_for_it(string $filter): void
    {
        $this->createFacetMovies();
        parse_str($filter, $query);
        $facets = $this->getJson('/api/v2/movies/facets?' . $filter)->assertOk()->json('data');
        $total = fn(array $over): int => $this->getJson('/api/v2/movies?per_page=1&' . http_build_query([...$query, ...$over]))->assertOk()->json('meta.pagination.total');

        foreach ($facets['enums'] as $key => $options) {
            foreach ($options as $value => $count) {
                self::assertSame($total([$key => $value]), $count, "{$filter} {$key}={$value}");
            }
        }

        self::assertSame(['lt60' => $total(['runtime_min' => '', 'runtime_max' => 59]), 'mid' => $total(['runtime_min' => 60, 'runtime_max' => 120]), 'gt120' => $total(['runtime_min' => 121, 'runtime_max' => ''])], $facets['runtime']);

        foreach (['genres' => 'genre', 'makers' => 'maker', 'series' => 'series', 'labels' => 'label', 'sources' => 'source'] as $facet => $key) {
            foreach ($facets[$facet] as $entry) {
                self::assertSame($total([$key => $entry['name']]), $entry['n'], "{$filter} {$key}={$entry['name']}");
            }
        }

        foreach ($facets['people'] as $person) {
            self::assertSame($total(['actress_id' => $person['id']]), $person['n'], "{$filter} {$person['name']}");
        }

        self::assertSame($total(['released_from' => '', 'released_to' => '']) > 0, $facets['years'] !== null);
    }

    private function createFacetMovies(): void
    {
        $cast = Performer::factory()->create(['name_romaji' => 'Facet Star', 'cup' => 'D']);

        foreach (range(1, 12) as $i) {
            $movie = Movie::factory()->create([
                'display_code' => "FCT-{$i}", 'title_en' => $i % 2 === 0 ? 'facet even' : 'facet odd', 'release_date' => (2020 + $i % 6) . '-02-01', 'runtime_minutes' => $i % 4 === 0 ? null : 30 * ($i % 6),
                'censored' => $i % 3 === 0 ? null : $i % 2, 'completeness_tier' => 1 + $i % 3, 'crawled_at' => now()->subDays($i * 3 - 2), 'maker' => $i % 5 === 0 ? null : 'Maker One',
                'series' => $i % 2 === 0 ? 'S 1' : null, 'label' => 'L 1', 'delisted_at' => $i === 12 ? now() : null,
            ]);
            DB::table('movie_sources')->insert(['movie_id' => $movie->id, 'site_slug' => $i % 2 === 0 ? 'alpha' : 'beta', 'mongo_id' => "facet-{$i}", 'crawled_at' => now()]);

            if ($i % 2 === 0) {
                MoviePerformer::factory()->create(['movie_id' => $movie->id, 'performer_id' => $cast->id]);
                DB::table('movie_media')->insert(['movie_id' => $movie->id, 'kind' => $i % 4 === 0 ? 'hls' : 'magnet', 'url' => "https://media.test/{$i}", 'source_slug' => 'alpha', 'crawled_at' => now()]);
            }

            foreach ($i % 3 === 0 ? ['drama'] : ['drama', 'comedy'] as $key) {
                $genre = Genre::query()->firstOrCreate(['label_normalized' => $key], ['label_raw' => ucfirst($key)]);
                DB::table('movie_genres')->insert(['movie_id' => $movie->id, 'genre_id' => $genre->id, 'source_slug' => 'alpha', 'crawled_at' => now()]);
            }
        }

        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();
    }
}

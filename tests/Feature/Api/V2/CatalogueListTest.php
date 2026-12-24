<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V2;

use App\Services\Api\V2\Catalogue\CatalogueWarmer;
use Tests\Support\Api\V2\FakeReadModelDatabase;
use Tests\Support\Api\V2\ReadModelRows;

/** The movie and performer lists and facets: paging, sorting and shaping run for real over canned search-table rows. */
final class CatalogueListTest extends V2TestCase
{
    private FakeReadModelDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = FakeReadModelDatabase::install();
    }

    public function test_the_movie_list_pairs_each_movie_with_its_first_cast_members_and_paginates(): void
    {
        $this->database
            ->answer('count(*) AS n FROM rm_movies', [['n' => '50']])
            ->answer('p.id = ANY', [ReadModelRows::performer(['id' => 7]), ReadModelRows::performer(['id' => 8, 'name_romaji' => 'Aoi Sola'])])
            ->answer('FROM rm_movies m WHERE', [
                ReadModelRows::movie(),
                ReadModelRows::movie(['id' => 2, 'code' => 'BBB-002', 'performer_ids' => '{8,99}']),
                ReadModelRows::movie(['id' => 3, 'code' => 'CCC-003', 'performer_ids' => '{}']),
            ]);

        $response = $this->getJson('/api/v2/movies?per_page=20&page=2')->assertOk();

        $response->assertJsonPath('meta.pagination', ['page' => 2, 'per_page' => 20, 'total' => 50, 'pages' => 3]);
        self::assertSame(['AAA-001', 'BBB-002', 'CCC-003'], array_column($response->json('data'), 'code'));
        self::assertSame([7, 8], array_column($response->json('data.0.performers'), 'id'));
        self::assertSame([8], array_column($response->json('data.1.performers'), 'id'));
        self::assertSame([], $response->json('data.2.performers'));
        self::assertStringContainsString('OFFSET 20', $this->database->queries()[0]);
        self::assertStringContainsString('m.release_date DESC', $this->database->queries()[0]);
    }

    public function test_a_search_term_sorts_by_relevance_unless_a_sort_is_given_and_paging_is_clamped(): void
    {
        $this->database->answer('count(*) AS n FROM rm_movies', [['n' => 0]])->answer('FROM rm_movies m WHERE', []);

        $this->getJson('/api/v2/movies?q=abc&per_page=500&page=0')->assertOk()->assertJsonPath('meta.pagination', ['page' => 1, 'per_page' => 96, 'total' => 0, 'pages' => 1]);
        self::assertStringContainsString('m.code_norm = upper', $this->database->queries()[0]);

        $this->getJson('/api/v2/movies?q=abc&sort=rating&per_page=0')->assertOk()->assertJsonPath('meta.pagination.per_page', 24);
        self::assertStringContainsString('m.score DESC', $this->database->queries()[2]);
    }

    public function test_the_performer_list_defaults_to_featured_and_shapes_each_performer(): void
    {
        $this->database
            ->answer('count(*) AS n FROM rm_performers', [['n' => 1]])
            ->answer('FROM rm_performers p WHERE', [ReadModelRows::performer()]);

        $response = $this->getJson('/api/v2/performers')->assertOk();

        $response->assertJsonPath('data.0.slug', '7-yui-hatano')->assertJsonPath('meta.pagination.per_page', 24);
        self::assertStringContainsString('p.photo_url IS NOT NULL', $this->database->queries()[0]);
    }

    public function test_performers_of_matching_movies_are_ranked_by_how_many_movies_they_share(): void
    {
        $this->database
            ->answer('count(*) AS n', [['n' => 1]])
            ->answer('c.together', [ReadModelRows::performer(['together' => 4])]);

        $response = $this->getJson('/api/v2/performers?in_movies=1&genre=Drama')->assertOk();

        $response->assertJsonPath('data.0.together', 4);
        self::assertStringContainsString('c.together DESC, p.movie_count DESC', $this->database->queries()[0]);
    }

    public function test_the_movie_facets_count_every_option_against_the_other_filters(): void
    {
        $this->database->lenient()->answer('unnest(m.genres)', [['name' => 'Drama', 'n' => 9]])->answer('FILTER', [ReadModelRows::FACET_OPTIONS]);

        $response = $this->getJson('/api/v2/movies/facets?maker=Maker')->assertOk();

        $response->assertJsonPath('data.genres.0', ['name' => 'Drama', 'n' => 9])->assertJsonPath('data.years', null);
        self::assertSame(['censored', 'uncensored'], array_keys($response->json('data.enums.censored')));
        self::assertSame(['lt60' => 1, 'mid' => 2, 'gt120' => 3], $response->json('data.runtime'));
        $response->assertJsonPath('data.enums.has_magnet', ['1' => 6, '0' => 7]);
    }

    public function test_the_fixed_options_share_one_read_and_the_genres_are_counted_twice_only_when_filtered(): void
    {
        $this->database->lenient()->answer('FILTER', [['lo' => 1999, 'hi' => 2025] + ReadModelRows::FACET_OPTIONS]);

        $this->getJson('/api/v2/movies/facets?maker=Maker&tier_min=2&released_from=2000')->assertOk()->assertJsonPath('data.years', [1999, 2025]);
        self::assertCount(7, $this->database->queries());

        $this->getJson('/api/v2/movies/facets?genre=Drama')->assertOk();
        self::assertCount(7 + 8, $this->database->queries());
    }

    public function test_the_performer_facets_count_every_option_against_the_other_filters(): void
    {
        $this->database->lenient()->answer('p.cup AS name', [['name' => 'F', 'n' => 3]]);

        $response = $this->getJson('/api/v2/performers/facets?location=Tokyo')->assertOk();

        $response->assertJsonPath('data.cups.0', ['name' => 'F', 'n' => 3])->assertJsonPath('data.ages', null);
        self::assertSame(['active', 'retired'], array_keys($response->json('data.enums.status')));
    }

    public function test_the_unfiltered_facets_are_answered_from_the_cache_and_filtered_ones_are_not(): void
    {
        $this->database->lenient()->answer('FILTER', [ReadModelRows::FACET_OPTIONS])->answer('unnest(m.genres)', [['name' => 'Drama', 'n' => 9]])->answer('p.cup AS name', [['name' => 'F', 'n' => 3]]);
        $movies = $this->getJson('/api/v2/movies/facets')->assertOk();
        $performers = $this->getJson('/api/v2/performers/facets')->assertOk();
        $queries = count($this->database->queries());

        self::assertSame($movies->getContent(), $this->getJson('/api/v2/movies/facets?lang=en&genre=')->assertOk()->getContent());
        self::assertSame($performers->getContent(), $this->getJson('/api/v2/performers/facets?lang=en')->assertOk()->getContent());
        self::assertCount($queries, $this->database->queries());

        foreach (['/api/v2/movies/facets?q=love', '/api/v2/movies/facets?cup=F', '/api/v2/performers/facets?q=yui', '/api/v2/performers/facets?genre=Drama', '/api/v2/performers/facets?cup=F'] as $url) {
            $before = count($this->database->queries());
            $this->getJson($url)->assertOk();
            self::assertGreaterThan($before, count($this->database->queries()), $url);
        }
    }

    public function test_warming_replaces_the_cached_facets_and_catalogues_so_the_next_visitor_runs_no_query(): void
    {
        $stale = FakeReadModelDatabase::install()->lenient()->answer('FILTER', [ReadModelRows::FACET_OPTIONS])->answer('unnest(m.genres)', [['name' => 'Old', 'n' => 1, 'count' => 1, 'cover' => null]]);
        $this->getJson('/api/v2/movies/facets')->assertOk()->assertJsonPath('data.genres.0.name', 'Old');
        $this->getJson('/api/v2/catalogs/genres')->assertOk()->assertJsonPath('data.0.name', 'Old');
        self::assertNotSame([], $stale->queries());

        $this->database = FakeReadModelDatabase::install()->lenient()->answer('FILTER', [ReadModelRows::FACET_OPTIONS])->answer('unnest(m.genres)', [['name' => 'New', 'n' => 2, 'count' => 2, 'cover' => null]]);
        app(CatalogueWarmer::class)->warm();
        $queries = count($this->database->queries());

        $this->getJson('/api/v2/movies/facets')->assertOk()->assertJsonPath('data.genres.0.name', 'New');
        $this->getJson('/api/v2/performers/facets')->assertOk();

        foreach (['genres', 'makers', 'series', 'labels', 'years', 'cups', 'blood-types', 'locations'] as $kind) {
            $this->getJson("/api/v2/catalogs/{$kind}")->assertOk();
        }

        $this->getJson('/api/v2/catalogs/genres')->assertOk()->assertJsonPath('data.0.name', 'New');
        self::assertCount($queries, $this->database->queries());
    }
}

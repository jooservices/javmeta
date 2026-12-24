<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V2;

use App\Services\Api\V2\Catalogue\ReadModelRefresh;
use App\Services\Api\V2\Discovery\ReadCache;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Api\V2\FakeReadModelDatabase;
use Tests\Support\Api\V2\FlakyCacheStore;
use Tests\Support\Api\V2\ReadModelRows;

/** xcrawler:read-models:refresh: reports a refusal cleanly (SQLite, busy lock) and prints the rows of every rebuilt table. */
final class RefreshReadModelsCommandTest extends V2TestCase
{
    public function test_on_sqlite_it_fails_with_a_message_and_touches_nothing(): void
    {
        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('The read models exist only on PostgreSQL.')->assertFailed();
    }

    public function test_it_fails_when_another_rebuild_holds_the_lock(): void
    {
        $database = FakeReadModelDatabase::install()->driver('pgsql')->lenient()->answer('pg_try_advisory_lock', [['locked' => false]]);

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('Another read-model rebuild is running.')->assertFailed();
        self::assertSame([], $database->statements());
    }

    public function test_it_prints_the_row_count_of_every_rebuilt_table_and_releases_the_lock(): void
    {
        $database = FakeReadModelDatabase::install()->driver('pgsql')->lenient()
            ->answer('pg_try_advisory_lock', [['locked' => true]])->answer('FILTER (WHERE NOT m.delisted', [ReadModelRows::FACET_OPTIONS])
            ->answer('FROM rm_performers_new', [['n' => 5]])
            ->answer('FROM rm_movies_new', [['n' => 7]])
            ->answer('FROM rm_perf_attr_new', [['n' => 9]]);

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_performers: 5 rows')->expectsOutput('rm_movies: 7 rows')->expectsOutput('rm_perf_attr: 9 rows')->assertSuccessful();

        self::assertContains('SELECT pg_advisory_unlock(?)', $database->queries());
        self::assertNotContains('TRUNCATE rm_perf_attr', $database->statements(), 'readers must not wait for the pairs');
        self::assertSame([], array_filter($database->statements(), static fn(string $sql): bool => str_starts_with($sql, 'UPDATE')));
    }

    public function test_a_failing_rebuild_still_releases_the_lock(): void
    {
        $database = FakeReadModelDatabase::install()->driver('pgsql')->lenient()->answer('pg_try_advisory_lock', [['locked' => true]])->answer('FILTER (WHERE NOT m.delisted', [ReadModelRows::FACET_OPTIONS]);
        $database->failStatementsWith('boom');

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('boom')->assertFailed();
        $queries = $database->queries();
        self::assertStringContainsString('pg_advisory_unlock', end($queries));
    }

    public function test_a_rebuild_warms_the_cached_facets_and_catalogues_after_the_lock_is_released(): void
    {
        $database = FakeReadModelDatabase::install()->driver('pgsql')->lenient()->answer('pg_try_advisory_lock', [['locked' => true]])->answer('FILTER (WHERE NOT m.delisted', [ReadModelRows::FACET_OPTIONS]);
        Cache::put('api-v2:facets:movies', ['genres' => 'before the rebuild'], 600);

        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        $unlocked = array_search('SELECT pg_advisory_unlock(?)', $database->queries(), true);
        $warmed = array_filter($database->queries(), static fn(string $sql): bool => str_contains($sql, 'unnest(m.genres)'));
        self::assertGreaterThan($unlocked, array_key_first($warmed));
        self::assertSame([], Cache::get('api-v2:facets:movies')['genres']);
        self::assertSame([], Cache::get('api-v2:catalog:locations'));
    }

    public function test_a_run_without_a_change_only_confirms_the_tables(): void
    {
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        $database = $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('The catalogue did not change since the last rebuild; nothing to do.')->assertSuccessful();
        self::assertSame(['UPDATE rm_refresh SET refreshed_at = now()'], $database->statements());
        self::assertCount(1, $database->queries());

        $this->artisan('xcrawler:read-models:refresh', ['--force' => true])->expectsOutput('rm_movies: 0 rows')->assertSuccessful();
        $this->catalogue(11);
        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_movies: 0 rows')->assertSuccessful();
    }

    public function test_an_unchanged_catalogue_is_rebuilt_once_the_tables_are_too_old(): void
    {
        self::assertGreaterThan(ReadModelRefresh::MAX_AGE_SECONDS, ReadCache::UNTIL_REFRESH_SECONDS);
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();
        $this->travel(ReadModelRefresh::MAX_AGE_SECONDS + 1)->seconds();

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_movies: 0 rows')->assertSuccessful();
    }

    public function test_a_failed_rebuild_or_unknown_counters_never_count_as_current(): void
    {
        $this->catalogue(10)->failStatementsWith('boom');
        $this->artisan('xcrawler:read-models:refresh')->assertFailed();
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_movies: 0 rows')->assertSuccessful();

        foreach ([1, 2] as $ignored) {
            $this->catalogue(null);
            $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_movies: 0 rows')->assertSuccessful();
        }
    }

    public function test_a_forced_rebuild_that_fails_in_the_warming_is_retried_by_the_next_ordinary_run(): void
    {
        $store = FlakyCacheStore::install();
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        $this->catalogue(10);
        $store->fail('put', 'api-v2:facets:movies', 'refuse');
        $this->artisan('xcrawler:read-models:refresh', ['--force' => true])->assertFailed();

        $store->heal();
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_movies: 0 rows')->assertSuccessful();
    }

    public function test_a_forced_rebuild_is_refused_while_the_old_marker_cannot_be_removed(): void
    {
        $store = FlakyCacheStore::install();
        $this->catalogue(10);
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        $database = $this->catalogue(10);
        $store->fail('forget', 'read-models:built-from', 'refuse');
        $this->artisan('xcrawler:read-models:refresh', ['--force' => true])
            ->expectsOutput('The read-model marker could not be removed; nothing was rebuilt.')
            ->assertFailed();

        self::assertSame([], $database->statements(), 'No table is touched while a stale marker would survive a failed rebuild.');
    }

    private function catalogue(?int $writes): FakeReadModelDatabase
    {
        return FakeReadModelDatabase::install()->driver('pgsql')->lenient()
            ->answer('pg_try_advisory_lock', [['locked' => true]])
            ->answer('FILTER (WHERE NOT m.delisted', [ReadModelRows::FACET_OPTIONS])
            ->answer('pg_stat_get_tuples_inserted', $writes === null ? [] : [['name' => 'movies', 'file' => 1, 'inserted' => $writes, 'updated' => 0, 'deleted' => 0]]);
    }
}

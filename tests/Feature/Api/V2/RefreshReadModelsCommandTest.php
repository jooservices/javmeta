<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V2;

use Illuminate\Support\Facades\Cache;
use Tests\Support\Api\V2\FakeReadModelDatabase;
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
        $database = FakeReadModelDatabase::install()->driver('pgsql')->answer('pg_try_advisory_lock', [['locked' => false]]);

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('Another read-model rebuild is running.')->assertFailed();
        self::assertSame([], $database->statements());
    }

    public function test_it_prints_the_row_count_of_every_rebuilt_table_and_releases_the_lock(): void
    {
        $database = FakeReadModelDatabase::install()->driver('pgsql')->lenient()
            ->answer('pg_try_advisory_lock', [['locked' => true]])->answer('FILTER (WHERE NOT m.delisted', [ReadModelRows::FACET_OPTIONS])
            ->answer('FROM rm_performers_new', [['n' => 5]])
            ->answer('FROM rm_movies_new', [['n' => 7]])
            ->answer('FROM rm_perf_attr', [['n' => 9]]);

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('rm_performers: 5 rows')->expectsOutput('rm_movies: 7 rows')->expectsOutput('rm_perf_attr: 9 rows')->assertSuccessful();

        self::assertContains('SELECT pg_advisory_unlock(?)', $database->queries());
        self::assertContains('TRUNCATE rm_perf_attr', $database->statements());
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
}

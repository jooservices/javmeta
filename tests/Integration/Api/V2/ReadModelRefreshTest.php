<?php

declare(strict_types=1);

namespace Tests\Integration\Api\V2;

use App\Models\Genre;
use App\Models\Movie;
use App\Models\MoviePerformer;
use App\Models\Performer;
use Illuminate\Support\Facades\DB;

/** The rebuild of the search tables on real PostgreSQL: their content, their indexes and when a rebuild is skipped. */
final class ReadModelRefreshTest extends PostgresApiTestCase
{
    private Movie $movie;

    protected function setUp(): void
    {
        parent::setUp();
        $busy = Performer::factory()->create(['name_romaji' => 'Busy Star']);
        $rare = Performer::factory()->create(['name_romaji' => 'Rare Star']);
        $nameless = Performer::factory()->create(['name_romaji' => null]);
        $this->movie = Movie::factory()->create(['display_code' => 'AAA-001', 'title_jp' => null, 'title_en' => 'First Alpha', 'maker' => 'Maker One', 'series' => null, 'label' => null]);
        $second = Movie::factory()->create(['display_code' => 'BBB-002', 'title_jp' => null, 'title_en' => 'Second', 'maker' => null, 'series' => 'S', 'label' => 'L']);
        $third = Movie::factory()->create(['display_code' => 'CCC-003', 'title_jp' => null, 'title_en' => 'Third', 'maker' => null, 'series' => null, 'label' => null]);
        Movie::factory()->create(['display_code' => 'DDD-004', 'title_jp' => null, 'title_en' => 'Fourth', 'maker' => null, 'series' => null, 'label' => null]);

        foreach ([[$this->movie, $rare], [$this->movie, $busy], [$second, $busy], [$third, $nameless]] as [$movie, $performer]) {
            MoviePerformer::factory()->create(['movie_id' => $movie->id, 'performer_id' => $performer->id]);
        }

        $genre = Genre::query()->create(['label_normalized' => 'drama', 'label_raw' => 'Drama']);
        DB::table('movie_genres')->insert(['movie_id' => $this->movie->id, 'genre_id' => $genre->id, 'source_slug' => 'alpha', 'crawled_at' => now()]);
    }

    public function test_the_search_text_carries_the_cast_with_the_busiest_performer_first(): void
    {
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        $rows = DB::table('rm_movies')->orderBy('code')->get(['code', 'performer_names', 'search_text'])->map(static fn(object $row): array => array_values((array) $row))->all();
        self::assertSame([
            ['AAA-001', 'Busy Star Rare Star', 'aaa-001 first alpha maker one busy star rare star'],
            ['BBB-002', 'Busy Star', 'bbb-002 second s busy star'],
            ['CCC-003', null, 'ccc-003 third'],
            ['DDD-004', null, 'ddd-004 fourth'],
        ], $rows);
        self::assertSame(
            ['genre Drama 2', 'label L 1', 'maker Maker One 2', 'series S 1'],
            DB::table('rm_perf_attr')->selectRaw("kind || ' ' || name || ' ' || count(*) AS line")->groupBy('kind', 'name')->orderBy('kind')->pluck('line')->all(),
        );
    }

    public function test_a_rebuild_keeps_every_index_and_writes_each_table_once(): void
    {
        $shape = static fn(): array => array_map(static fn(object $index): string => (string) preg_replace('/INDEX \S+ ON/', 'INDEX ON', $index->definition), DB::select("SELECT pg_get_indexdef(indexrelid) AS definition FROM pg_index WHERE indrelid IN ('rm_movies'::regclass, 'rm_performers'::regclass, 'rm_perf_attr'::regclass) ORDER BY 1"));
        $before = $shape();
        sort($before);

        foreach ([1, 2] as $ignored) {
            $this->artisan('xcrawler:read-models:refresh', ['--force' => true])->assertSuccessful();
        }

        $after = $shape();
        sort($after);
        self::assertSame($before, $after);
        self::assertSame(0, (int) DB::scalar("SELECT pg_stat_get_xact_tuples_updated('rm_movies'::regclass::oid)"));
        self::assertGreaterThan(0, (float) DB::scalar("SELECT reltuples FROM pg_class WHERE oid = 'rm_movies'::regclass"));
        self::assertSame([], DB::select("SELECT 1 FROM pg_class WHERE relname LIKE 'rm\\_%\\_new%'"));
    }

    public function test_an_unchanged_catalogue_is_not_rebuilt_but_confirmed_as_current(): void
    {
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();
        $table = $this->file('rm_movies');
        DB::table('rm_refresh')->update(['refreshed_at' => '2020-01-01']);

        $this->artisan('xcrawler:read-models:refresh')->expectsOutput('The catalogue did not change since the last rebuild; nothing to do.')->assertSuccessful();

        self::assertSame($table, $this->file('rm_movies'));
        self::assertSame(0, DB::table('rm_refresh')->where('refreshed_at', '<', '2021-01-01')->count());

        $this->artisan('xcrawler:read-models:refresh', ['--force' => true])->assertSuccessful();
        self::assertNotSame($table, $this->file('rm_movies'));
    }

    public function test_every_table_the_search_tables_are_built_from_triggers_a_rebuild(): void
    {
        $performer = Performer::query()->value('id');
        $changes = [
            'movies' => fn() => DB::table('movies')->where('id', $this->movie->id)->update(['title_en' => 'Renamed']),
            'performers' => fn() => DB::table('performers')->where('id', $performer)->update(['location' => 'Tokyo']),
            'genres' => fn() => DB::table('genres')->update(['label_raw' => 'Drama 2']),
            'movie_genres' => fn() => DB::table('movie_genres')->delete(),
            'movie_performers' => fn() => DB::table('movie_performers')->where('movie_id', $this->movie->id)->delete(),
            'movie_media' => fn() => DB::table('movie_media')->insert(['movie_id' => $this->movie->id, 'kind' => 'magnet', 'url' => 'magnet:x', 'source_slug' => 'alpha', 'crawled_at' => now()]),
            'movie_sources' => fn() => DB::table('movie_sources')->insert(['movie_id' => $this->movie->id, 'site_slug' => 'alpha', 'mongo_id' => 'm1', 'crawled_at' => now()]),
            'performer_aliases' => fn() => DB::table('performer_aliases')->insert(['performer_id' => $performer, 'alias' => 'Other Name', 'kind' => 'aka']),
            'performer_media' => fn() => DB::table('performer_media')->insert(['performer_id' => $performer, 'kind' => 'image', 'url' => 'https://img.test/p.jpg', 'source_slug' => 'alpha', 'crawled_at' => now()]),
            'a truncated table' => fn() => DB::statement('TRUNCATE performer_media'),
        ];
        $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();

        foreach ($changes as $name => $change) {
            $table = $this->file('rm_movies');
            $change();
            $this->artisan('xcrawler:read-models:refresh')->assertSuccessful();
            self::assertNotSame($table, $this->file('rm_movies'), $name);
        }
    }

    public function test_a_locked_reader_causes_bounded_swap_failure_without_blocking_other_readers_or_replacing_the_previous_table(): void
    {
        config(['database.connections.pgsql_holder' => config('database.connections.pgsql'), 'database.connections.pgsql_observer' => config('database.connections.pgsql')]);
        $holder = DB::connection('pgsql_holder');
        $observer = DB::connection('pgsql_observer');
        $observer->statement("SET statement_timeout = '2500ms'");

        $tables = ['rm_performers', 'rm_movies', 'rm_perf_attr'];
        $previousFiles = array_combine($tables, array_map(fn(string $table): int => $this->file($table), $tables));
        foreach ($tables as $table) {
            DB::table('rm_refresh')->updateOrInsert(['name' => $table], ['refreshed_at' => '2020-01-01', 'row_count' => 17, 'duration_ms' => 23]);
        }
        $previousMarks = DB::table('rm_refresh')->whereIn('name', $tables)->get(['name', 'row_count', 'duration_ms'])->keyBy('name');
        \Illuminate\Support\Facades\Cache::put('api-v2:read-models:built-from', 'previous-marker', 21_600);

        $holder->beginTransaction();
        $holderPid = (int) $holder->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $holder->table('rm_movies')->limit(1)->get(['id']);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, 'artisan', 'xcrawler:read-models:refresh', '--force'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        self::assertIsResource($process);
        $started = hrtime(true);

        try {
            $deadline = microtime(true) + 5;
            $waiting = false;
            while (microtime(true) < $deadline) {
                $waiting = (bool) $observer->selectOne(
                    "SELECT 1 FROM pg_stat_activity WHERE pid <> ? AND datname = current_database() AND wait_event_type = 'Lock' AND query LIKE 'DROP TABLE rm_movies%' LIMIT 1",
                    [$holderPid],
                );
                if ($waiting) {
                    break;
                }
                usleep(20_000);
            }
            self::assertTrue($waiting, 'The refresh must reach the locked table swap.');

            $readStarted = hrtime(true);
            $readerResult = $observer->selectOne('SELECT count(*) AS total FROM rm_movies');
            $readerMilliseconds = (hrtime(true) - $readStarted) / 1_000_000;
            self::assertNotNull($readerResult);
            self::assertLessThanOrEqual(2_200, $readerMilliseconds, 'A new reader must be released by the swap lock timeout.');

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;
            $holder->commit();
            $elapsedMilliseconds = (hrtime(true) - $started) / 1_000_000;

            self::assertSame(1, $exitCode, trim((string) $stdout . (string) $stderr));
            self::assertStringContainsString('after 5 attempts', (string) $stdout . (string) $stderr);
            self::assertStringContainsString('lock timeout', strtolower((string) $stdout . (string) $stderr));
            self::assertGreaterThanOrEqual(9_000, $elapsedMilliseconds);
            self::assertLessThan(20_000, $elapsedMilliseconds);
            foreach ($tables as $table) {
                self::assertSame($previousFiles[$table], $this->file($table), $table . ' must keep its previous relation after the failed set swap.');
                $mark = DB::table('rm_refresh')->where('name', $table)->first(['row_count', 'duration_ms']);
                self::assertSame($previousMarks[$table]->row_count, $mark->row_count);
                self::assertSame($previousMarks[$table]->duration_ms, $mark->duration_ms);
            }
            self::assertSame('previous-marker', \Illuminate\Support\Facades\Cache::get('api-v2:read-models:built-from'));
            self::assertSame([], DB::select("SELECT 1 FROM pg_class WHERE relname LIKE 'rm\\_%\\_new%'"));
        } finally {
            if ($process !== null) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
        }
    }

    private function file(string $table): int
    {
        return (int) DB::scalar('SELECT pg_relation_filenode(?::regclass)', [$table]);
    }
}

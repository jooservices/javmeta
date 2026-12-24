<?php

declare(strict_types=1);

namespace App\Repositories\ReadModels;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Rebuilds rm_performers, rm_movies and rm_perf_attr from the normalised tables. Each table is built beside the live one and
 * swapped by name in one transaction, so a reader never sees an empty or mixed set and a failed rebuild keeps the previous data.
 * The indexes are created after the rows are in: one bulk build costs far less than an update of every index per row.
 */
final class ReadModelRefresher
{
    private const LOCK_KEY = 726_001;
    private const SWAP_LOCK_TIMEOUT_MILLISECONDS = 2_000;

    public function __construct(private readonly ReadModelSwapRetry $swapRetry) {}

    /** @return array<string, int> rows per table */
    public function refresh(): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('The read models exist only on PostgreSQL.');
        }

        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(?) AS locked', [self::LOCK_KEY])->locked) {
            throw new RuntimeException('Another read-model rebuild is running.');
        }

        try {
            // Build in dependency order, then swap the complete set atomically.
            $queries = [
                'rm_performers' => ReadModelQueries::PERFORMERS,
                'rm_movies' => ReadModelQueries::MOVIES,
                'rm_perf_attr' => ReadModelQueries::PERFORMER_PAIRS,
            ];
            $started = microtime(true);
            $rows = [];

            foreach ($queries as $table => $select) {
                $rows[$table] = $this->build($table, $select);
            }

            try {
                $this->swap(array_keys($queries));
            } catch (Throwable $exception) {
                foreach (array_keys($queries) as $table) {
                    try {
                        DB::unprepared("DROP TABLE IF EXISTS {$table}_new");
                    } catch (Throwable $cleanupFailure) {
                        throw new RuntimeException(
                            $exception->getMessage() . '; temporary table cleanup failed: ' . $cleanupFailure->getMessage(),
                            previous: $exception,
                        );
                    }
                }

                throw $exception;
            }

            foreach ($rows as $table => $count) {
                $this->record($table, $count, $started);
            }

            return $rows;
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }

    /** Records that the tables, built earlier, still show the current catalogue. */
    public function confirm(): void
    {
        DB::statement('UPDATE rm_refresh SET refreshed_at = now()');
    }

    private function build(string $table, string $select): int
    {
        $new = "{$table}_new";
        DB::unprepared("DROP TABLE IF EXISTS {$new}");
        DB::unprepared("CREATE TABLE {$new} (LIKE {$table} INCLUDING ALL)");
        $indexes = $this->indexes($new);

        foreach (array_keys($indexes) as $index) {
            DB::unprepared("DROP INDEX {$index}");
        }

        DB::unprepared("INSERT INTO {$new} {$select}");

        foreach ($indexes as $definition) {
            DB::unprepared($definition);
        }

        DB::unprepared("ANALYZE {$new}");
        $count = (int) DB::selectOne("SELECT count(*) AS n FROM {$new}")->n;

        return $count;
    }

    /** @param list<string> $tables */
    private function swap(array $tables): void
    {
        $this->swapRetry->run('read-model tables', function () use ($tables): void {
            DB::transaction(function () use ($tables): void {
                DB::statement("SET LOCAL lock_timeout = '" . self::SWAP_LOCK_TIMEOUT_MILLISECONDS . "ms'");

                foreach ($tables as $table) {
                    $new = "{$table}_new";
                    DB::unprepared("DROP TABLE {$table}");
                    DB::unprepared("ALTER TABLE {$new} RENAME TO {$table}");

                    foreach (DB::select('SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname LIKE ?', [$table, "{$new}%"]) as $index) {
                        DB::unprepared('ALTER INDEX "' . $index->indexname . '" RENAME TO "' . str_replace($new, $table, $index->indexname) . '"');
                    }
                }
            });
        });
    }

    /** @return array<string, string> the definition of every index that does not belong to a constraint, by name */
    private function indexes(string $table): array
    {
        $indexes = DB::select('SELECT i.indexrelid::regclass::text AS name, pg_get_indexdef(i.indexrelid) AS definition FROM pg_index i WHERE i.indrelid = ?::regclass AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid)', [$table]);

        return array_map(strval(...), array_column($indexes, 'definition', 'name'));
    }

    private function record(string $table, int $rows, float $started): void
    {
        DB::statement(
            'INSERT INTO rm_refresh(name, refreshed_at, row_count, duration_ms) VALUES (?, now(), ?, ?) ON CONFLICT (name) DO UPDATE SET refreshed_at = now(), row_count = EXCLUDED.row_count, duration_ms = EXCLUDED.duration_ms',
            [$table, $rows, (int) ((microtime(true) - $started) * 1000)],
        );
    }
}

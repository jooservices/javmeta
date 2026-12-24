<?php

declare(strict_types=1);

namespace App\Repositories\ReadModels;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Rebuilds rm_performers, rm_movies and rm_perf_attr from the normalised tables. Each table is built beside the live one and
 * swapped by name in one transaction, so a reader never sees an empty table and a failed rebuild keeps the previous data.
 * The indexes are created after the rows are in: one bulk build costs far less than an update of every index per row.
 */
final class ReadModelRefresher
{
    private const LOCK_KEY = 726_001;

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
            // In this order: the movies read the names from rm_performers and the pairs read rm_movies.
            return [
                'rm_performers' => $this->rebuild('rm_performers', ReadModelQueries::PERFORMERS),
                'rm_movies' => $this->rebuild('rm_movies', ReadModelQueries::MOVIES),
                'rm_perf_attr' => $this->rebuild('rm_perf_attr', ReadModelQueries::PERFORMER_PAIRS),
            ];
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }

    /** Records that the tables, built earlier, still show the current catalogue. */
    public function confirm(): void
    {
        DB::statement('UPDATE rm_refresh SET refreshed_at = now()');
    }

    private function rebuild(string $table, string $select): int
    {
        $started = microtime(true);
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

        DB::transaction(function () use ($table, $new): void {
            DB::unprepared("DROP TABLE {$table}");
            DB::unprepared("ALTER TABLE {$new} RENAME TO {$table}");

            foreach (DB::select('SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname LIKE ?', [$table, "{$new}%"]) as $index) {
                DB::unprepared('ALTER INDEX "' . $index->indexname . '" RENAME TO "' . str_replace($new, $table, $index->indexname) . '"');
            }
        });

        $this->record($table, $count, $started);

        return $count;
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

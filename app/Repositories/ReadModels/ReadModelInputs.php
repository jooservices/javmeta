<?php

declare(strict_types=1);

namespace App\Repositories\ReadModels;

use Illuminate\Support\Facades\DB;

/** Tells whether the tables the search tables are built from were written to, without reading them. */
final class ReadModelInputs
{
    /** Every table ReadModelQueries reads, apart from the search tables themselves. */
    private const TABLES = ['movies', 'performers', 'genres', 'movie_genres', 'movie_performers', 'movie_media', 'movie_sources', 'performer_aliases', 'performer_media'];

    /**
     * A value that differs after any write to a source table and after a change of the queries themselves; null when that
     * is not known. It is made of the row counters PostgreSQL keeps per table, plus those of the open transaction, and of
     * the file of each table, which TRUNCATE replaces.
     *
     * A session reports its counters a moment after its commit. A write that is missing here at the start of a rebuild
     * therefore shows up at the next check and causes one rebuild too many, never one too few.
     */
    public function fingerprint(): ?string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return null;
        }

        $tables = DB::select(
            "SELECT t.name, pg_relation_filenode(t.oid) AS file, pg_stat_get_tuples_inserted(t.oid) + pg_stat_get_xact_tuples_inserted(t.oid) AS inserted, pg_stat_get_tuples_updated(t.oid) + pg_stat_get_xact_tuples_updated(t.oid) AS updated, pg_stat_get_tuples_deleted(t.oid) + pg_stat_get_xact_tuples_deleted(t.oid) AS deleted FROM (SELECT name, name::regclass::oid AS oid FROM unnest(?::text[]) AS name) t WHERE current_setting('track_counts') = 'on' ORDER BY t.name",
            ['{' . implode(',', self::TABLES) . '}'],
        );

        return $tables === [] ? null : hash('sha256', json_encode([$tables, ReadModelQueries::PERFORMERS, ReadModelQueries::MOVIES, ReadModelQueries::PERFORMER_PAIRS], JSON_THROW_ON_ERROR));
    }
}

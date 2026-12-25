<?php

declare(strict_types=1);

namespace App\Repositories\Api\V2;

use Illuminate\Support\Facades\DB;

/**
 * Every distinct value of a catalogue kind with how many movies (or performers) carry it and a cover. PostgreSQL only.
 *
 * The cover belongs to the newest movie, the best rated movie of a year or the busiest performer. Ordering the covers of
 * every group sorted millions of URLs on disk, so the winner is found as one number instead: its rank in the high bits
 * and its row id in the low 32 bits. The largest number of a group names the row whose cover is read.
 */
final class CatalogEntriesRepository
{
    private const ID_RANGE = '4294967296';

    /** Movies without a date come last. */
    private const NEWEST = "coalesce(m.release_date - date '1900-01-01', -1000000)";

    /** Movies without a score come last; a score has two decimals. */
    private const BEST_RATED = 'coalesce((m.score * 100)::int, -1)';

    /** @var array<string, array{value: string, rank: string}> */
    private const MOVIE_KINDS = [
        'genres' => ['value' => "nullif(unnest(m.genres), '')", 'rank' => self::NEWEST],
        'makers' => ['value' => 'm.maker', 'rank' => self::NEWEST],
        'series' => ['value' => 'm.series', 'rank' => self::NEWEST],
        'labels' => ['value' => 'm.label', 'rank' => self::NEWEST],
        'years' => ['value' => 'm.year::text', 'rank' => self::BEST_RATED],
    ];

    /** @var array<string, string> */
    private const PERFORMER_KINDS = ['cups' => 'p.cup', 'blood-types' => 'p.blood_type', 'locations' => 'p.location'];

    /** @return list<string> */
    public function kinds(): array
    {
        return [...array_keys(self::MOVIE_KINDS), ...array_keys(self::PERFORMER_KINDS)];
    }

    public function isPerformerKind(string $kind): bool
    {
        return array_key_exists($kind, self::PERFORMER_KINDS);
    }

    /** @return list<array{name: string, count: int, cover: ?string}> */
    public function entries(string $kind): array
    {
        $rows = DB::select($this->isPerformerKind($kind)
            ? $this->select('rm_performers', 'p', self::PERFORMER_KINDS[$kind], 'p.movie_count', 'photo_url', 'TRUE')
            : $this->select('rm_movies', 'm', self::MOVIE_KINDS[$kind]['value'], self::MOVIE_KINDS[$kind]['rank'], 'cover_url', 'NOT m.delisted'));

        return array_map(static fn(object $row): array => ['name' => (string) $row->name, 'count' => (int) $row->count, 'cover' => $row->cover], $rows);
    }

    private function select(string $table, string $alias, string $value, string $rank, string $image, string $where): string
    {
        $range = self::ID_RANGE;

        return "SELECT k.name, k.count, c.{$image} AS cover FROM ("
            . 'SELECT v.name, count(*)::int AS count, max(v.best) AS best FROM ('
            . "SELECT {$value} AS name, CASE WHEN {$alias}.{$image} IS NOT NULL THEN {$rank}::bigint * {$range} + {$alias}.id END AS best FROM {$table} {$alias} WHERE {$where}"
            . ") v WHERE v.name IS NOT NULL GROUP BY v.name) k LEFT JOIN {$table} c ON c.id = (k.best & ({$range} - 1))::int";
    }
}

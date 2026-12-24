<?php

declare(strict_types=1);

namespace App\Repositories\Api\V2;

use App\Services\Api\V2\Catalogue\CatalogueFilters;
use App\Services\Api\V2\Catalogue\SqlConditions;
use Illuminate\Support\Facades\DB;

/**
 * The movie facets: every option counted with all OTHER filters applied (an option that would give nothing is simply absent).
 *
 * The matching movies are most of rm_movies for a broad filter, so one read of the table costs far more than the counting.
 * All yes/no options, the runtime ranges and the years therefore share one read; only the value lists have a query each.
 * PostgreSQL only.
 */
final class MovieFacetsRepository
{
    /** @var array<string, list<string>> the values offered for each filter with a fixed set of options */
    private const ENUMS = [
        'censored' => ['censored', 'uncensored'],
        'has_magnet' => ['1', '0'],
        'has_performers' => ['1'],
        'has_watch' => ['1'],
        'tier_min' => ['2', '3'],
        'crawled_days' => ['1', '7', '30'],
    ];

    private const RUNTIME_PRESETS = ['lt60' => ['runtime_min' => '', 'runtime_max' => '59'], 'mid' => ['runtime_min' => '60', 'runtime_max' => '120'], 'gt120' => ['runtime_min' => '121', 'runtime_max' => '']];

    private const YEAR_KEYS = ['released_from', 'released_to'];

    public function __construct(private readonly CatalogueFilters $filters) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function facets(array $query): array
    {
        $genres = $this->filters->movies($query, ['genre']);
        $genresNot = $this->filters->movies($query, ['genre_not']);
        $genreTally = $this->tallyEach('m.genres', $genres, 400);
        $options = $this->options($query);

        return [
            'genres' => $genreTally,
            'genresNot' => $genres->equals($genresNot) ? $genreTally : $this->tallyEach('m.genres', $genresNot, 400),
            'makers' => $this->tally('m.maker', $this->filters->movies($query, ['maker']), 5000),
            'series' => $this->tally('m.series', $this->filters->movies($query, ['series']), 5000),
            'labels' => $this->tally('m.label', $this->filters->movies($query, ['label']), 3000),
            'sources' => $this->tallyEach('m.sources', $this->filters->movies($query, ['source']), 40),
            'people' => $this->people($this->filters->movies($query, ['actress_id'])),
            'years' => $options['years'],
            'enums' => $options['enums'],
            'runtime' => $options['runtime'],
        ];
    }

    /**
     * Counts every fixed option in one read: the WHERE clause leaves out the filters these options replace, and each
     * count applies them again with its own option in place.
     *
     * @param array<string, mixed> $query
     * @return array{years: array{0: int, 1: int}|null, enums: array<string, array<int|string, int>>, runtime: array<string, int>}
     */
    private function options(array $query): array
    {
        $replaced = [...array_keys(self::ENUMS), 'runtime_min', 'runtime_max', ...self::YEAR_KEYS];
        $own = array_intersect_key($query, array_flip($replaced));
        $where = $this->filters->movies($query, $replaced);
        $years = $this->filters->movies(array_diff_key($own, array_flip(self::YEAR_KEYS)));
        $inRange = $years->sql() . ' AND m.year BETWEEN 1980 AND 2035';
        $columns = ["min(m.year) FILTER (WHERE {$inRange})::int AS lo", "max(m.year) FILTER (WHERE {$inRange})::int AS hi"];
        $bindings = [...$years->bindings(), ...$years->bindings()];

        foreach ($this->fixedOptions() as $name => $option) {
            $condition = $this->filters->movies(array_merge($own, $option));
            $columns[] = 'count(*) FILTER (WHERE ' . $condition->sql() . ") AS {$name}";
            array_push($bindings, ...$condition->bindings());
        }

        $row = (array) DB::selectOne('SELECT ' . implode(', ', $columns) . ' FROM rm_movies m WHERE ' . $where->sql(), [...$bindings, ...$where->bindings()]);
        $enums = [];

        foreach (self::ENUMS as $key => $values) {
            foreach ($values as $value) {
                $enums[$key][$value] = (int) $row["{$key}_{$value}"];
            }
        }

        return [
            'years' => $row['lo'] === null ? null : [(int) $row['lo'], (int) $row['hi']],
            'enums' => $enums,
            'runtime' => array_combine(array_keys(self::RUNTIME_PRESETS), array_map(static fn(string $preset): int => (int) $row["runtime_{$preset}"], array_keys(self::RUNTIME_PRESETS))),
        ];
    }

    /** @return array<string, array<string, string>> the filters each option sets, by the name of its column */
    private function fixedOptions(): array
    {
        $options = [];

        foreach (self::ENUMS as $key => $values) {
            foreach ($values as $value) {
                $options["{$key}_{$value}"] = [$key => $value];
            }
        }

        foreach (self::RUNTIME_PRESETS as $preset => $range) {
            $options["runtime_{$preset}"] = $range;
        }

        return $options;
    }

    /** @return list<array{name: string, n: int}> */
    private function tally(string $column, SqlConditions $where, int $limit): array
    {
        return $this->counted("SELECT {$column} AS name FROM rm_movies m WHERE " . $where->sql() . " AND {$column} IS NOT NULL", $where, $limit);
    }

    /**
     * Counts the elements of an array column. Unnesting in the select list streams the elements; a joined unnest()
     * stores them once per movie.
     *
     * @return list<array{name: string, n: int}>
     */
    private function tallyEach(string $column, SqlConditions $where, int $limit): array
    {
        return $this->counted("SELECT nullif(unnest({$column}), '') AS name FROM rm_movies m WHERE " . $where->sql(), $where, $limit);
    }

    /**
     * Groups by bytes: PostgreSQL cannot estimate a LIKE filter and may sort every value to group them, which takes
     * seconds with the language rules of the database. Only the listed options are put in language order.
     *
     * @return list<array{name: string, n: int}>
     */
    private function counted(string $values, SqlConditions $where, int $limit): array
    {
        $rows = DB::select("SELECT v.name COLLATE \"C\" AS name, count(*)::int AS n FROM ({$values}) v WHERE v.name IS NOT NULL GROUP BY 1 ORDER BY n DESC, v.name COLLATE \"C\" COLLATE \"default\" LIMIT {$limit}", $where->bindings());

        return array_map(static fn(object $r): array => ['name' => (string) $r->name, 'n' => (int) $r->n], $rows);
    }

    /** @return list<array{id: int, name: string, n: int}> */
    private function people(SqlConditions $where): array
    {
        return array_map(static fn(object $r): array => ['id' => (int) $r->id, 'name' => (string) $r->name, 'n' => (int) $r->n], DB::select('SELECT c.pid AS id, p.name_romaji AS name, c.n FROM (SELECT v.pid, count(*)::int AS n FROM (SELECT unnest(m.performer_ids) AS pid FROM rm_movies m WHERE ' . $where->sql() . ') v GROUP BY v.pid ORDER BY n DESC, v.pid LIMIT 120) c JOIN rm_performers p ON p.id = c.pid ORDER BY c.n DESC, c.pid', $where->bindings()));
    }
}

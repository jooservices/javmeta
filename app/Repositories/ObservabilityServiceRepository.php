<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\CrawlErrorCode;
use App\Models\CrawlEvent;
use App\Models\CrawlQueue;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/** Persistence boundary for observability records and metric snapshots. */
final class ObservabilityServiceRepository extends BusinessQueryRepository
{
    public function __construct(CrawlEvent $model)
    {
        parent::__construct($model);
    }

    /** @return list<object> */
    public function observationConflictRates(): array
    {
        if ($this->driverName() === 'pgsql') {
            return DB::select(<<<'SQL'
                SELECT field,
                       COUNT(*) FILTER (WHERE distinct_hashes >= 2)::float
                         / NULLIF(COUNT(*), 0) AS conflict_rate
                FROM (
                    SELECT movie_id, field, COUNT(DISTINCT value_hash) AS distinct_hashes
                    FROM movie_observations
                    GROUP BY movie_id, field
                ) per_movie
                GROUP BY field
            SQL);
        }

        return DB::select(<<<'SQL'
            SELECT field,
                   CAST(SUM(CASE WHEN distinct_hashes >= 2 THEN 1 ELSE 0 END) AS REAL)
                     / NULLIF(COUNT(*), 0) AS conflict_rate
            FROM (
                SELECT movie_id, field, COUNT(DISTINCT value_hash) AS distinct_hashes
                FROM movie_observations
                GROUP BY movie_id, field
            ) per_movie
            GROUP BY field
        SQL);
    }

    public function postgresConnectionCapacity(): ?object
    {
        if ($this->driverName() !== 'pgsql') {
            return null;
        }

        return DB::selectOne("SELECT COUNT(*)::int AS used, current_setting('max_connections')::int AS maximum FROM pg_stat_activity WHERE backend_type = 'client backend'");
    }

    /**
     * Detail rows that are done and have a successful fetch attempt since $since.
     *
     * A finished queue row keeps no completion time, so the attempt's created_at is that time. The attempt read is the
     * indexed created_at window; the queue rows for those ids are then read by primary key, in chunks of 500 so the
     * binding list stays under SQLite's variable limit. Several successful attempts for one row count once. A join
     * would let the planner start from the queue's kind index and scan the backlog instead of the hour.
     *
     * @return array<string, int> source slug => rows
     */
    public function detailRowsCompletedSince(DateTimeInterface $since): array
    {
        $ids = [];
        // Distinct and "crawl_queue_id IS NOT NULL" in SQL make SQLite drive this from the queue-id index and read
        // every attempt. Null ids are dropped and duplicates collapsed here, so the SQL predicate stays the created_at window.
        foreach ($this->tableQuery('crawl_fetch_attempts')
            ->where('created_at', '>=', $since)
            ->where('outcome', 'ok')
            ->pluck('crawl_queue_id') as $id) {
            if ($id !== null) {
                $ids[(string) $id] = $id;
            }
        }

        $counts = [];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $rows = $this->tableQuery('crawl_queue')
                ->whereIn('id', $chunk)
                ->where('status', CrawlQueue::STATUS_DONE)
                ->where('kind', CrawlQueue::KIND_DETAIL)
                ->groupBy('source_slug')
                ->selectRaw('source_slug, COUNT(*) as total')
                ->get();
            foreach ($rows as $row) {
                $source = (string) $row->source_slug;
                $counts[$source] = ($counts[$source] ?? 0) + (int) $row->total;
            }
        }

        return $counts;
    }

    /**
     * Fetch attempts since $since whose HTTP status is 429 or whose error code is rate_limited.
     *
     * One attempt that is both counts once. Each predicate is its own created_at range: a single OR makes SQLite scan
     * crawl_fetch_attempts_source_slug_created_at_index instead of searching crawl_fetch_attempts_created_at_index.
     * crawl_events is the wrong table: a 429 is stored there as kind blocked and the event has no HTTP status.
     *
     * @return array<string, int> source slug => attempts
     */
    public function rateLimitedAttemptsSince(DateTimeInterface $since): array
    {
        $counts = [];
        $seen = [];
        foreach ([
            ['http_status', 429],
            ['error_code', CrawlErrorCode::RateLimited->value],
        ] as [$column, $value]) {
            $rows = $this->tableQuery('crawl_fetch_attempts')
                ->where('created_at', '>=', $since)
                ->where($column, $value)
                ->get(['id', 'source_slug']);
            foreach ($rows as $row) {
                $id = (string) $row->id;
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $source = (string) $row->source_slug;
                $counts[$source] = ($counts[$source] ?? 0) + 1;
            }
        }

        return $counts;
    }
}

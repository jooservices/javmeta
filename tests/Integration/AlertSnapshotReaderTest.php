<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Alerts\DatabaseAlertSnapshotReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Events\QueryExecuted;
use App\Repositories\AlertSnapshotServiceRepository;

final class AlertSnapshotReaderTest extends IntegrationTestCase
{
    public function test_postgres_snapshot_excludes_skipped_attempts_and_counts_blocked_and_due_rows(): void
    {
        $this->travelTo('2026-11-02T12:34:00Z');
        self::assertSame('pgsql', DB::connection()->getDriverName());
        DB::table('sources')->insert([
            'slug' => 'alert-source',
            'name' => 'Alert source',
            'base_url' => 'https://example.test',
            'enabled' => true,
            'priority' => 1,
            'gap_seconds_default' => 1,
            'gap_seconds_current' => 1,
            'last_success_at' => now(),
        ]);

        foreach ([
            ['status' => 200, 'outcome' => 'ok', 'mitigated' => null],
            ['status' => 403, 'outcome' => 'error', 'mitigated' => null],
            ['status' => 500, 'outcome' => 'error', 'mitigated' => 'challenge'],
            ['status' => 200, 'outcome' => 'skipped', 'mitigated' => null],
        ] as $attempt) {
            DB::table('crawl_fetch_attempts')->insert([
                'created_at' => now(),
                'source_slug' => 'alert-source',
                'url_hash' => hash('sha256', 'https://example.test/' . $attempt['outcome'] . $attempt['status']),
                'method' => 'http',
                'started_at' => now(),
                'duration_ms' => 1,
                'http_status' => $attempt['status'],
                'cf_mitigated' => $attempt['mitigated'],
                'outcome' => $attempt['outcome'],
            ]);
        }

        DB::table('crawl_queue')->insert([
            'source_slug' => 'alert-source',
            'url' => 'https://example.test/due',
            'kind' => 'movie',
            'status' => 'pending',
            'next_attempt_at' => now()->subMinute(),
        ]);
        DB::table('crawl_queue')->insert([
            'source_slug' => 'alert-source',
            'url' => 'https://example.test/future',
            'kind' => 'movie',
            'status' => 'pending',
            'next_attempt_at' => now()->addMinute(),
        ]);

        $snapshot = app(DatabaseAlertSnapshotReader::class)->snapshot(CarbonImmutable::now()->subMinutes(15));

        self::assertSame(['attempts' => 3, 'successes' => 1, 'blocked' => 2], $snapshot['attempts_by_source']['alert-source']);
        self::assertContains('alert-source', $snapshot['enabled_sources']);
        self::assertSame(['alert-source' => 1], $snapshot['due_by_source']);
        self::assertTrue($snapshot['has_due_work']);
        self::assertNotNull($snapshot['postgres_connections']);
        self::assertNotNull($snapshot['postgres_connection_limit']);
    }

    public function test_entity_attempt_query_uses_an_index_and_stays_under_200_milliseconds_at_production_size(): void
    {
        self::assertSame('pgsql', DB::connection()->getDriverName());
        DB::beginTransaction();
        try {
            DB::statement(<<<'SQL'
                INSERT INTO crawl_fetch_attempts (created_at, source_slug, url_hash, method, started_at, duration_ms, http_status, outcome, kind)
                SELECT CURRENT_TIMESTAMP, 'entity-alert-benchmark', md5(attempt_id::text), 'http',
                       CURRENT_TIMESTAMP - ((400000 - attempt_id) * INTERVAL '1.108 seconds'), 1,
                       CASE WHEN attempt_id % 20 = 0 THEN 403 ELSE 200 END,
                       CASE WHEN attempt_id % 20 = 0 THEN 'error' ELSE 'ok' END,
                       CASE WHEN attempt_id % 4 = 0 THEN 'listing'
                            WHEN attempt_id % 4 = 1 THEN 'detail'
                            WHEN attempt_id % 4 = 2 THEN 'performer_listing'
                            ELSE 'performer_detail' END
                FROM generate_series(1, 400000) AS attempt_id
                SQL);
            DB::statement('ANALYZE crawl_fetch_attempts');

            $querySql = null;
            $queryBindings = [];
            DB::listen(static function (QueryExecuted $query) use (&$querySql, &$queryBindings): void {
                $querySql = $query->sql;
                $queryBindings = $query->bindings;
            });
            $now = CarbonImmutable::now('UTC');
            $started = hrtime(true);
            $counts = app(AlertSnapshotServiceRepository::class)->attemptsByEntity($now->subHours(2), $now);
            $elapsedMilliseconds = (hrtime(true) - $started) / 1_000_000;

            self::assertNotNull($querySql);
            self::assertGreaterThan(6000, array_sum(array_column($counts, 'attempts')));
            self::assertLessThan(7000, array_sum(array_column($counts, 'attempts')));
            self::assertLessThan(200, $elapsedMilliseconds, 'Entity query exceeded 200 ms: ' . number_format($elapsedMilliseconds, 2) . ' ms');

            $plan = DB::select('EXPLAIN (FORMAT JSON) ' . $querySql, $queryBindings);
            $planTree = json_decode((string) $plan[0]->{'QUERY PLAN'}, true, 512, JSON_THROW_ON_ERROR)[0]['Plan'];
            // The planner may pick the (kind, started_at) or the (started_at) index depending on the statistics;
            // what matters is that the 2-hour window is read through an index and never by scanning the table.
            $encodedPlan = json_encode($planTree, JSON_THROW_ON_ERROR);
            $indexConditions = $this->indexConditions($planTree);
            self::assertNotEmpty($indexConditions, 'The entity query plan must use an index scan node.');
            self::assertNotEmpty(
                array_filter($indexConditions, static fn(string $condition): bool
                    => preg_match('/started_at.*>=/is', $condition) === 1
                    && preg_match('/started_at.*<=/is', $condition) === 1),
                'The time-window bounds must appear in an index condition.',
            );
            self::assertStringNotContainsString('"Node Type":"Seq Scan"', $encodedPlan);
        } finally {
            DB::rollBack();
        }
    }

    /** @param array<string, mixed> $node
     *  @return list<string>
     */
    private function indexConditions(array $node): array
    {
        $conditions = [];
        if (in_array($node['Node Type'] ?? null, ['Index Scan', 'Index Only Scan', 'Bitmap Index Scan'], true)
            && is_string($node['Index Cond'] ?? null)) {
            $conditions[] = $node['Index Cond'];
        }

        foreach (($node['Plans'] ?? []) as $child) {
            if (is_array($child)) {
                array_push($conditions, ...$this->indexConditions($child));
            }
        }

        return $conditions;
    }
}

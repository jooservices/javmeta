<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Workers;

use App\Services\Workers\PostgresConnectionBudget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guards the values the repository ships, not an operator's environment override; live numbers are checked during rollout.
 */
final class ConnectionBudgetInvariantTest extends TestCase
{
    public function test_shipped_worker_ceiling_alert_threshold_and_role_limit_form_a_strict_ladder(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
        ]);
        Cache::put('javmeta:postgres:role-connection-limit:' . DB::connection()->getName(), 200, 300);

        $summary = app(PostgresConnectionBudget::class)->summary(1);
        $reserve = (int) config('javmeta_queues.postgres_connection_budget.reserve');
        $alertPercent = (int) config('javmeta_alerts.pg_connections_max_percent');
        $threshold = (int) floor(200 * $alertPercent / 100);

        self::assertSame(30, $reserve);
        self::assertSame(200, $summary['role_limit']);
        self::assertSame(170, $summary['process_ceiling']);
        self::assertSame(180, $threshold);
        self::assertLessThan($threshold, $summary['process_ceiling']);
        self::assertLessThan(200, $threshold);
    }

    public function test_sixty_percent_alert_threshold_does_not_clear_the_worker_ceiling(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
            'javmeta_alerts.pg_connections_max_percent' => 60,
        ]);
        Cache::put('javmeta:postgres:role-connection-limit:' . DB::connection()->getName(), 200, 300);

        $summary = app(PostgresConnectionBudget::class)->summary(1);
        $threshold = (int) floor(200 * (int) config('javmeta_alerts.pg_connections_max_percent') / 100);

        self::assertSame(170, $summary['process_ceiling']);
        self::assertSame(120, $threshold);
        self::assertGreaterThanOrEqual($threshold, $summary['process_ceiling']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Workers;

use App\Services\Workers\PostgresConnectionBudget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class PostgresConnectionBudgetTest extends TestCase
{
    public function test_worker_demand_above_the_reserved_role_budget_is_refused(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections' => [
                'pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
            'javmeta_alerts.postgres_connection_budget_warning_percent' => 75,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Configured PostgreSQL connection demand (91) exceeds the safe role budget (90).');

        app(PostgresConnectionBudget::class)->assertWithinBudget(91);
    }

    public function test_role_budget_is_inclusive_and_warning_threshold_is_calculated_from_role_limit(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections' => [
                'pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
            'javmeta_alerts.postgres_connection_budget_warning_percent' => 75,
        ]);
        $budget = app(PostgresConnectionBudget::class);

        $budget->assertWithinBudget(90);
        $belowWarning = $budget->summary(89);
        $atWarning = $budget->summary(90);

        self::assertSame(90, $belowWarning['budget_limit']);
        self::assertSame(90.0, $belowWarning['warning_threshold']);
        self::assertFalse($belowWarning['warning']);
        self::assertTrue($atWarning['warning']);
    }

    public function test_demand_counts_named_postgres_connections_and_read_write_pools(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections' => [
                'pgsql' => ['driver' => 'pgsql', 'database' => 'testing', 'read' => [], 'write' => []],
                'pgsql_read' => ['driver' => 'pgsql', 'database' => 'testing'],
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
            'javmeta_alerts.postgres_connection_budget_warning_percent' => 75,
        ]);

        $summary = app(PostgresConnectionBudget::class)->summary(30);

        self::assertSame(3, $summary['connections_per_worker']);
        self::assertSame(90, $summary['demand']);
        self::assertTrue($summary['within_budget']);
    }

    public function test_negative_worker_demand_and_invalid_budget_settings_are_rejected(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections' => [
                'pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 120,
            'javmeta_alerts.postgres_connection_budget_warning_percent' => 75,
        ]);
        $budget = app(PostgresConnectionBudget::class);

        try {
            $budget->summary(-1);
            self::fail('Negative worker demand should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Configured worker process count cannot be negative.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PostgreSQL connection budget configuration is invalid.');
        $budget->summary(1);
    }

    public function test_database_role_limit_is_used_and_process_ceiling_uses_budget(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 80,
        ]);
        Cache::put('javmeta:postgres:role-connection-limit:' . DB::connection()->getName(), 200, 300);

        $summary = app(PostgresConnectionBudget::class)->summary(1);

        self::assertSame(200, $summary['role_limit']);
        self::assertSame('database', $summary['role_limit_source']);
        self::assertSame(120, $summary['budget_limit']);
        self::assertSame(120, $summary['process_ceiling']);
    }

    public function test_non_postgres_default_uses_configured_role_limit(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections' => [
                'pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
        ]);

        $summary = app(PostgresConnectionBudget::class)->summary(1);

        self::assertSame(120, $summary['role_limit']);
        self::assertSame('config', $summary['role_limit_source']);
    }

    public function test_role_limit_reader_exception_falls_back_to_configuration(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
        ]);
        Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache down'));

        $summary = app(PostgresConnectionBudget::class)->summary(1);

        self::assertSame(120, $summary['role_limit']);
        self::assertSame('config', $summary['role_limit_source']);
    }

    public function test_cached_role_limit_below_one_falls_back_to_configuration(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing'],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 30,
        ]);
        Cache::put('javmeta:postgres:role-connection-limit:' . DB::connection()->getName(), 0, 300);

        $summary = app(PostgresConnectionBudget::class)->summary(1);

        self::assertSame(120, $summary['role_limit']);
        self::assertSame('config', $summary['role_limit_source']);
    }

    public function test_process_ceiling_accounts_for_read_write_split(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['driver' => 'pgsql', 'database' => 'testing', 'read' => [], 'write' => []],
            'javmeta_queues.postgres_connection_budget.role_limit' => 120,
            'javmeta_queues.postgres_connection_budget.reserve' => 0,
        ]);
        Cache::put('javmeta:postgres:role-connection-limit:' . DB::connection()->getName(), 120, 300);

        $summary = app(PostgresConnectionBudget::class)->summary(1);

        self::assertSame(2, $summary['connections_per_worker']);
        self::assertSame(120, $summary['budget_limit']);
        self::assertSame(60, $summary['process_ceiling']);
    }
}

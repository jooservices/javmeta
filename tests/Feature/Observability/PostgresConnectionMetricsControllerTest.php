<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class PostgresConnectionMetricsControllerTest extends TestCase
{
    public function test_metrics_endpoint_exposes_connection_demand_limits_and_warning_as_prometheus_gauges(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections' => ['pgsql' => ['driver' => 'pgsql']],
            'javmeta_queues.workers_per_queue' => 1,
            'javmeta_queues.browser_workers_per_queue' => 1,
            'javmeta_queues.retry.workers_per_queue' => 1,
            'javmeta_queues.worker_queue_overrides' => [],
            'javmeta_queues.worker_node_overrides' => [],
            'javmeta_queues.postgres_connection_budget' => [
                'role_limit' => 100,
                'reserve' => 20,
                'worker_nodes' => 1,
                'primary_nodes' => 0,
            ],
            'javmeta_alerts.postgres_connection_budget_warning_percent' => 75,
        ]);
        $this->mockPostgresUsage(45, 200);

        $response = $this->get('/metrics');

        $response->assertOk();
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString("javmeta_postgres_connection_demand 17\n", (string) $response->getContent());
        self::assertStringContainsString("javmeta_postgres_connection_role_limit 100\n", (string) $response->getContent());
        self::assertStringContainsString("javmeta_postgres_connection_budget_limit 80\n", (string) $response->getContent());
        self::assertMatchesRegularExpression('/javmeta_postgres_connection_demand_warning_threshold 75(?:\.0+)?\n/', (string) $response->getContent());
        self::assertStringContainsString("javmeta_postgres_connection_demand_warning 0\n", (string) $response->getContent());
        self::assertFalse($response->headers->has('Set-Cookie'));
    }

    public function test_metrics_endpoint_exposes_current_role_connections_and_utilization(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections' => ['pgsql' => ['driver' => 'pgsql']],
        ]);
        $this->mockPostgresUsage(40, 200);

        $response = $this->get('/metrics')->assertOk();
        $content = (string) $response->getContent();

        self::assertStringContainsString("javmeta_postgres_role_connections_used 40\n", $content);
        self::assertStringContainsString("javmeta_postgres_role_connections_max 200\n", $content);
        self::assertStringContainsString("javmeta_postgres_role_connection_utilization 0.200\n", $content);
    }

    /** @return array<string, array{int, string}> */
    public static function utilizationRatios(): array
    {
        return [
            '12 of 200 is 6 percent' => [12, '0.060'],
            '118 of 200 is 59 percent' => [118, '0.590'],
            '122 of 200 is 61 percent' => [122, '0.610'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('utilizationRatios')]
    public function test_the_utilization_ratio_keeps_three_decimals(int $connections, string $expected): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections' => ['pgsql' => ['driver' => 'pgsql']],
        ]);
        $this->mockPostgresUsage($connections, 200);

        $content = (string) $this->get('/metrics')->assertOk()->getContent();

        self::assertStringContainsString("javmeta_postgres_role_connection_utilization {$expected}\n", $content);
    }

    private function mockPostgresUsage(int $connections, int $limit): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->twice()->andReturn('pgsql');
        $connection->shouldReceive('getName')->once()->andReturn('pgsql');
        $connection->shouldReceive('selectOne')->twice()->andReturn(
            (object) ['connection_count' => $connections],
            (object) ['connection_limit' => $limit],
        );
        DB::shouldReceive('connection')->twice()->andReturn($connection);
        Cache::shouldReceive('remember')->once()->andReturnUsing(static fn(string $key, int $seconds, callable $callback): int => $callback());
    }
}

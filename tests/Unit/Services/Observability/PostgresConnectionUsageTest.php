<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Observability;

use App\Services\Observability\PostgresConnectionUsage;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class PostgresConnectionUsageTest extends TestCase
{
    public function test_it_returns_null_for_non_postgres_connections(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->twice()->andReturn('sqlite');
        DB::shouldReceive('connection')->twice()->andReturn($connection);

        $usage = new PostgresConnectionUsage();

        self::assertNull($usage->currentRoleLimit());
        self::assertNull($usage->currentRoleConnections());
    }

    public function test_it_reads_and_caches_the_current_role_connection_limit(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('getName')->once()->andReturn('pgsql');
        $connection->shouldReceive('selectOne')->once()->withArgs(static fn(string $query): bool => str_contains($query, 'current_setting'))
            ->andReturn((object) ['connection_limit' => 200]);
        DB::shouldReceive('connection')->once()->andReturn($connection);
        Cache::shouldReceive('get')->once()->with('javmeta:postgres:role-connection-limit:pgsql')->andReturn(null);
        Cache::shouldReceive('put')->once()->with('javmeta:postgres:role-connection-limit:pgsql', 200, 300);

        self::assertSame(200, (new PostgresConnectionUsage())->currentRoleLimit());
    }

    public function test_it_returns_a_cached_string_role_limit_as_an_integer(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('getName')->once()->andReturn('pgsql');
        DB::shouldReceive('connection')->once()->andReturn($connection);
        Cache::shouldReceive('get')->once()->with('javmeta:postgres:role-connection-limit:pgsql')->andReturn('200');

        self::assertSame(200, (new PostgresConnectionUsage())->currentRoleLimit());
    }

    public function test_cached_role_limit_below_one_returns_null(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->times(3)->andReturn('pgsql');
        $connection->shouldReceive('getName')->times(3)->andReturn('pgsql');
        DB::shouldReceive('connection')->times(3)->andReturn($connection);
        Cache::shouldReceive('get')->times(3)->with('javmeta:postgres:role-connection-limit:pgsql')->andReturn('0', 0, 'abc');

        $usage = new PostgresConnectionUsage();

        self::assertNull($usage->currentRoleLimit());
        self::assertNull($usage->currentRoleLimit());
        self::assertNull($usage->currentRoleLimit());
    }

    public function test_it_reports_current_role_sessions_and_utilization(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('selectOne')->once()->andReturn((object) ['connection_count' => 12]);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('getName')->once()->andReturn('pgsql');
        $connection->shouldReceive('selectOne')->once()->andReturn((object) ['connection_limit' => 200]);
        DB::shouldReceive('connection')->twice()->andReturn($connection);
        Cache::shouldReceive('get')->once()->with('javmeta:postgres:role-connection-limit:pgsql')->andReturn(null);
        Cache::shouldReceive('put')->once()->with('javmeta:postgres:role-connection-limit:pgsql', 200, 300);

        self::assertSame(
            ['connections' => 12, 'limit' => 200, 'percent' => 6.0],
            (new PostgresConnectionUsage())->snapshot(),
        );
    }

    public function test_it_returns_null_when_the_current_role_cannot_be_resolved(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
        $connection->shouldReceive('getName')->once()->andReturn('pgsql');
        $connection->shouldReceive('selectOne')->once()->andReturn(null);
        DB::shouldReceive('connection')->once()->andReturn($connection);
        Cache::shouldReceive('get')->once()->with('javmeta:postgres:role-connection-limit:pgsql')->andReturn(null);
        Cache::shouldReceive('put')->once()->with('javmeta:postgres:role-connection-limit:pgsql', null, 300);

        self::assertNull((new PostgresConnectionUsage())->currentRoleLimit());
    }
}

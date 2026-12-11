<?php

declare(strict_types=1);

namespace App\Services\Observability;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class PostgresConnectionUsage
{
    private const ROLE_LIMIT_CACHE_SECONDS = 300;

    public function currentRoleLimit(): ?int
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return null;
        }

        return Cache::remember(
            'javmeta:postgres:role-connection-limit:' . $connection->getName(),
            self::ROLE_LIMIT_CACHE_SECONDS,
            static function () use ($connection): ?int {
                $row = $connection->selectOne("SELECT CASE WHEN role.rolconnlimit = -1 THEN current_setting('max_connections')::integer ELSE role.rolconnlimit END AS connection_limit FROM pg_roles AS role WHERE role.rolname = current_user");

                return isset($row->connection_limit) ? max(1, (int) $row->connection_limit) : null;
            },
        );
    }

    public function currentRoleConnections(): ?int
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return null;
        }

        $row = $connection->selectOne("SELECT COUNT(*)::integer AS connection_count FROM pg_stat_activity WHERE backend_type = 'client backend' AND usename = current_user");

        return max(0, (int) ($row->connection_count ?? 0));
    }

    /** @return array{connections: int|null, limit: int|null, percent: float|null} */
    public function snapshot(): array
    {
        $connections = $this->currentRoleConnections();
        $limit = $this->currentRoleLimit();

        return [
            'connections' => $connections,
            'limit' => $limit,
            'percent' => $connections === null || $limit === null ? null : round($connections / $limit * 100, 1),
        ];
    }
}

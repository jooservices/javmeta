<?php

declare(strict_types=1);

namespace Tests\Integration\Support;

use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Facades\DB;

final class DatabaseProbeQueueJob extends Job
{
    public static int $backendPid = 0;

    public function fire(): void
    {
        self::$backendPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $this->delete();
    }

    public function attempts(): int
    {
        return 1;
    }

    public function getJobId(): string
    {
        return 'connection-pool-probe';
    }

    public function getRawBody(): string
    {
        return '{"displayName":"connection-pool-probe","data":{}}';
    }
}

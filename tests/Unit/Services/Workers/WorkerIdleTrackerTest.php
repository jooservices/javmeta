<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Workers;

use App\Services\Workers\WorkerIdleTracker;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class WorkerIdleTrackerTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_waits_until_a_worker_has_been_idle_for_thirty_seconds(): void
    {
        $tracker = new WorkerIdleTracker();
        Carbon::setTestNow('2026-12-09 10:00:00');

        self::assertFalse($tracker->shouldDisconnect());
        Carbon::setTestNow(now()->addSeconds(29));
        self::assertFalse($tracker->shouldDisconnect());
        Carbon::setTestNow(now()->addSecond());
        self::assertTrue($tracker->shouldDisconnect());
    }

    public function test_a_completed_job_restarts_the_idle_period(): void
    {
        $tracker = new WorkerIdleTracker();
        Carbon::setTestNow('2026-12-09 10:00:00');
        self::assertFalse($tracker->shouldDisconnect());
        Carbon::setTestNow(now()->addSeconds(30));
        self::assertTrue($tracker->shouldDisconnect());

        $tracker->jobFinished();

        self::assertFalse($tracker->shouldDisconnect());
    }

    public function test_zero_disables_queue_connection_recycling_for_rollback(): void
    {
        config(['javmeta_queues.postgres_disconnect_idle_seconds' => 0]);
        $tracker = new WorkerIdleTracker();
        Carbon::setTestNow('2026-12-09 10:00:00');
        self::assertFalse($tracker->shouldDisconnect());
        Carbon::setTestNow(now()->addHour());

        self::assertFalse($tracker->shouldDisconnect());
    }
}

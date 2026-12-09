<?php

declare(strict_types=1);

namespace Tests\Unit\Listeners;

use App\Listeners\TrackWorkerJobCompletion;
use App\Services\Workers\WorkerIdleTracker;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

final class TrackWorkerJobCompletionTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_successful_job_completion_restarts_the_idle_timer(): void
    {
        $this->assertCompletionRestartsTimer(Mockery::mock(JobProcessed::class));
    }

    public function test_failed_job_completion_restarts_the_idle_timer(): void
    {
        $this->assertCompletionRestartsTimer(Mockery::mock(JobFailed::class));
    }

    private function assertCompletionRestartsTimer(JobProcessed|JobFailed $event): void
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $tracker = app(WorkerIdleTracker::class);
        $tracker->shouldDisconnect();
        Carbon::setTestNow(now()->addSeconds(30));
        self::assertTrue($tracker->shouldDisconnect());

        (new TrackWorkerJobCompletion($tracker))->handle($event);

        self::assertFalse($tracker->shouldDisconnect());
    }
}

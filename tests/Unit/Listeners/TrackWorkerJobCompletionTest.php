<?php

declare(strict_types=1);

namespace Tests\Unit\Listeners;

use App\Listeners\TrackWorkerJobCompletion;
use App\Services\Workers\WorkerIdleTracker;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use RuntimeException;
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

    public function test_a_successful_attempt_restarts_the_idle_timer(): void
    {
        $this->assertAttemptRestartsTimer(new JobAttempted('redis', Mockery::mock(\Illuminate\Contracts\Queue\Job::class)));
    }

    public function test_a_retryable_exception_restarts_the_idle_timer_too(): void
    {
        $this->assertAttemptRestartsTimer(new JobAttempted('redis', Mockery::mock(\Illuminate\Contracts\Queue\Job::class), new RuntimeException('retry me')));
    }

    public function test_the_listener_is_registered_for_every_attempt_and_not_only_for_the_final_outcome(): void
    {
        $registered = static fn(string $event): bool => in_array(TrackWorkerJobCompletion::class, Event::getRawListeners()[$event] ?? [], true);

        self::assertTrue($registered(JobAttempted::class));
        self::assertFalse($registered(JobProcessed::class));
        self::assertFalse($registered(JobFailed::class));
    }

    private function assertAttemptRestartsTimer(JobAttempted $event): void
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

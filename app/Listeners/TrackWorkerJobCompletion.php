<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Workers\WorkerIdleTracker;
use Illuminate\Queue\Events\JobAttempted;

final class TrackWorkerJobCompletion
{
    public function __construct(private readonly WorkerIdleTracker $idle) {}

    public function handle(JobAttempted $event): void
    {
        $this->idle->jobFinished();
    }
}

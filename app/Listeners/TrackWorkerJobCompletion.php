<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Workers\WorkerIdleTracker;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;

final class TrackWorkerJobCompletion
{
    public function __construct(private readonly WorkerIdleTracker $idle) {}

    public function handle(JobProcessed|JobFailed $event): void
    {
        $this->idle->jobFinished();
    }
}

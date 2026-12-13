<?php

declare(strict_types=1);

namespace App\Services\Workers;

final class WorkerIdleTracker
{
    private ?int $idleSince = null;

    public function jobFinished(): void
    {
        $this->idleSince = now()->getTimestamp();
    }

    public function shouldDisconnect(): bool
    {
        $this->idleSince ??= now()->getTimestamp();
        $idleSeconds = (int) config('javmeta_queues.postgres_disconnect_idle_seconds', 30);

        return $idleSeconds > 0 && now()->getTimestamp() - $this->idleSince >= $idleSeconds;
    }
}

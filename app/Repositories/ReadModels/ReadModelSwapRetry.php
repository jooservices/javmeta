<?php

declare(strict_types=1);

namespace App\Repositories\ReadModels;

use Closure;
use RuntimeException;
use Throwable;

final class ReadModelSwapRetry
{
    private const ATTEMPTS = 5;
    private const RETRY_DELAY_MICROSECONDS = 100_000;

    public function run(string $target, Closure $swap): void
    {
        $failure = null;

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $swap();

                return;
            } catch (Throwable $exception) {
                $failure = $exception;

                if ($attempt < self::ATTEMPTS) {
                    usleep(self::RETRY_DELAY_MICROSECONDS);
                }
            }
        }

        throw new RuntimeException(
            "Could not swap {$target} after " . self::ATTEMPTS . ' attempts: ' . $failure->getMessage(),
            previous: $failure,
        );
    }
}

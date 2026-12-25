<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories\ReadModels;

use App\Repositories\ReadModels\ReadModelSwapRetry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReadModelSwapRetryTest extends TestCase
{
    public function test_it_returns_after_the_first_successful_swap(): void
    {
        $attempts = 0;

        (new ReadModelSwapRetry())->run('read-model tables', static function () use (&$attempts): void {
            $attempts++;
        });

        self::assertSame(1, $attempts);
    }

    public function test_it_reports_the_final_reason_after_five_failed_attempts(): void
    {
        $attempts = 0;

        try {
            (new ReadModelSwapRetry())->run('read-model tables', static function () use (&$attempts): void {
                $attempts++;
                throw new RuntimeException('lock timeout');
            });
            self::fail('The swap must fail after exhausting its attempts.');
        } catch (RuntimeException $exception) {
            self::assertSame(5, $attempts);
            self::assertSame('Could not swap read-model tables after 5 attempts: lock timeout', $exception->getMessage());
            self::assertSame('lock timeout', $exception->getPrevious()?->getMessage());
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The pauses crawlerx asked for while its HTTP was faked: the Maker CMS date gap between the pages of a date and the
 * per-host polite gap. tests/Support/crawlerx-pauses.php records each one here instead of sleeping it, so the
 * contract tests do not wait seconds per page; the sum is the virtual time that has passed.
 */
final class RecordedCrawlerxDelays
{
    /** @var list<int> microseconds */
    private static array $delays = [];

    public static function record(int $microseconds): void
    {
        self::$delays[] = $microseconds;
    }

    public static function elapsedSeconds(): float
    {
        return array_sum(self::$delays) / 1_000_000;
    }

    /** @return list<int> */
    public static function all(): array
    {
        return self::$delays;
    }

    public static function reset(): void
    {
        self::$delays = [];
    }
}

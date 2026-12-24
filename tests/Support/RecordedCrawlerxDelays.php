<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The pauses crawlerx asked for while its HTTP was faked. The Maker CMS date walker sleeps its configured gap between
 * the pages of a date with a plain usleep() call; the test namespace function in crawlerx-date-gap.php records that
 * request here instead of waiting, so the contract tests do not spend five real seconds per page.
 */
final class RecordedCrawlerxDelays
{
    /** @var list<int> microseconds */
    private static array $delays = [];

    public static function record(int $microseconds): void
    {
        self::$delays[] = $microseconds;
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

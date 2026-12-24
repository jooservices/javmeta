<?php

declare(strict_types=1);

// Test-only. An unqualified usleep() or microtime() call inside a namespace resolves to a function of that namespace
// before the global one, so defining them here makes crawlerx's own pauses instant without touching the library:
// the Maker CMS date walker (Types/Listing.php) and the per-host polite gap of HostThrottle (Guard). The pause is
// recorded and added to a virtual clock, so every later reservation sees the time that would have passed.
// Loaded by Tests\Support\RunsCrawlerxFixtures while crawlerx HTTP is faked.

namespace JOOservices\CrawlerX\Adapters\Shared\MakerCms\Types {
    use Tests\Support\RecordedCrawlerxDelays;

    function usleep(int $microseconds): void
    {
        RecordedCrawlerxDelays::record($microseconds);
    }
}

namespace JOOservices\CrawlerX\Fetch\Guard {
    use Tests\Support\RecordedCrawlerxDelays;

    function usleep(int $microseconds): void
    {
        RecordedCrawlerxDelays::record($microseconds);
    }

    function microtime(bool $asFloat = false): string|float
    {
        return $asFloat ? \microtime(true) + RecordedCrawlerxDelays::elapsedSeconds() : \microtime(false);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use Illuminate\Support\Facades\Cache;

/**
 * The seconds one feeder run pays for, turned into a number of rows.
 *
 * Scheduled runs continue where the previous one ended, so a slow or skipped run delays its rows instead of losing them,
 * and the runs together never exceed the per-minute limit. A gap is paid back up to MAX_SECONDS, one minute of the limit.
 */
final readonly class FeedRunBudget
{
    public const int MAX_SECONDS = 60;

    private const string PAID_UNTIL_KEY = 'javmeta:crawl:feed-pool:paid-until';

    private function __construct(private int $from, private int $until) {}

    /** A manual run: one interval, without touching the account of the scheduled runs. */
    public static function forOneInterval(int $interval): self
    {
        $now = now()->getTimestamp();

        return new self($now, $now + $interval);
    }

    /** A scheduled run. Call it only when the run really feeds: the time it returns is spent. */
    public static function sincePreviousRun(int $interval): self
    {
        $now = now()->getTimestamp();
        $until = $now + $interval;
        $paidUntil = (int) Cache::get(self::PAID_UNTIL_KEY, $now);
        // An interval that was just shortened leaves the previous run ahead of this one; there is nothing to pay yet.
        $until = max($until, $paidUntil);
        Cache::put(self::PAID_UNTIL_KEY, $until, 86400);

        return new self(max($paidUntil, $until - self::MAX_SECONDS), $until);
    }

    /** Rows this run may dispatch. */
    public function rows(int $limitPerMinute): int
    {
        return $this->granted($limitPerMinute, $this->until) - $this->granted($limitPerMinute, $this->from);
    }

    private function granted(int $limitPerMinute, int $timestamp): int
    {
        return intdiv($limitPerMinute * $timestamp, 60);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Crawl;

use Illuminate\Support\Facades\Cache;

/**
 * What the shared cache remembers about the listing passes of a source, so that a pass over known pages can end early.
 *
 * The state is an optimisation, never a source of truth: whatever is missing (new source, flushed cache) reads as "this is a
 * deep pass that has just begun", so losing it costs extra page reads and can never cut a source short.
 *
 * @phpstan-type Chain array{deep: bool, pages: int, items: int, known: int, print: string, repeats: int}
 */
final class ListingPassState
{
    private const TTL_DAYS = 400;

    /** @var Chain */
    private const DEEP_START = ['deep' => true, 'pages' => 0, 'items' => 0, 'known' => 0, 'print' => '', 'repeats' => 0];

    /**
     * The progress handed to a page by the page before it.
     *
     * @return Chain
     */
    public function chain(string $source, string $url): array
    {
        /** @var Chain $state */
        $state = array_replace(self::DEEP_START, (array) Cache::get($this->chainKey($source, $url), []));

        return $state;
    }

    /** True when a deep pass handed its progress to this page and the page has not been read since. */
    public function carriesDeepPass(string $source, string $url): bool
    {
        $state = Cache::get($this->chainKey($source, $url));

        return is_array($state) && ($state['deep'] ?? false) === true;
    }

    /** @param Chain $chain */
    public function handOver(string $source, string $url, array $chain): void
    {
        Cache::put($this->chainKey($source, $url), $chain, now()->addDays(self::TTL_DAYS));
    }

    /** Reads the page and those behind it only until enough known pages follow each other. */
    public function startShallow(string $source, string $url): void
    {
        $this->handOver($source, $url, ['deep' => false] + self::DEEP_START);
    }

    /** Marks a page created by a deep pass as part of it, so a failed page still holds the loop until its retries are used up. */
    public function startDeep(string $source, string $url): void
    {
        $this->handOver($source, $url, self::DEEP_START);
    }

    public function forgetChain(string $source, string $url): void
    {
        Cache::forget($this->chainKey($source, $url));
    }

    /** Remembers which kind of pass read a page last, so that a deep pass knows the finished pages it still has to read. */
    public function recordRead(string $source, string $url, bool $deep): void
    {
        if ($deep) {
            Cache::forget($this->shallowReadKey($source, $url));

            return;
        }
        Cache::put($this->shallowReadKey($source, $url), true, now()->addDays(self::TTL_DAYS));
    }

    public function wasReadShallow(string $source, string $url): bool
    {
        return Cache::has($this->shallowReadKey($source, $url));
    }

    /** A deep pass read a page now; the interval to the next deep pass counts from the last such page. */
    public function touchDeepPass(string $source, string $kind): void
    {
        Cache::put($this->passKey('deep', $source, $kind), now()->getTimestamp(), now()->addDays(self::TTL_DAYS));
    }

    public function deepPassIsDue(string $source, string $kind): bool
    {
        $last = Cache::get($this->passKey('deep', $source, $kind));
        $interval = max(1, (int) config('javmeta_sources.defaults.loop.deep_pass_interval_days', 14)) * 86400;

        return ! is_numeric($last) || now()->getTimestamp() - (int) $last >= $interval;
    }

    public function recordPage(string $source, string $kind, bool $foundNew): void
    {
        $key = $this->passKey('found-new', $source, $kind);
        if ($foundNew) {
            Cache::put($key, true, now()->addDays(self::TTL_DAYS));

            return;
        }
        Cache::add($key, false, now()->addDays(self::TTL_DAYS));
    }

    /** True only when the pass read at least one page and no page had a new item. */
    public function passFoundNothing(string $source, string $kind): bool
    {
        return Cache::get($this->passKey('found-new', $source, $kind)) === false;
    }

    public function forgetPass(string $source, string $kind): void
    {
        Cache::forget($this->passKey('found-new', $source, $kind));
    }

    public function pageRetries(int $queueId): int
    {
        return (int) Cache::get($this->retryKey($queueId), 0);
    }

    public function countPageRetry(int $queueId): void
    {
        Cache::put($this->retryKey($queueId), $this->pageRetries($queueId) + 1, now()->addDays(self::TTL_DAYS));
    }

    public function forgetPageRetries(int $queueId): void
    {
        Cache::forget($this->retryKey($queueId));
    }

    private function chainKey(string $source, string $url): string
    {
        return 'crawl:listing-chain:' . $source . ':' . hash('sha256', $url);
    }

    private function shallowReadKey(string $source, string $url): string
    {
        return 'crawl:listing-shallow-read:' . $source . ':' . hash('sha256', $url);
    }

    private function passKey(string $what, string $source, string $kind): string
    {
        return 'crawl:listing-pass:' . $what . ':' . $source . ':' . $kind;
    }

    private function retryKey(int $queueId): string
    {
        return 'crawl:listing-retries:' . $queueId;
    }
}

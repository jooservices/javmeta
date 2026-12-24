<?php

declare(strict_types=1);

namespace App\Services\Api\V2\Discovery;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Shared cache of expensive read-only answers (statistics, highlights, facets, catalogue word lists). */
final class ReadCache
{
    /**
     * Lifetime of an answer that the read-model refresh overwrites. It is longer than the longest pause between two
     * rebuilds (ReadModelRefresh::MAX_AGE_SECONDS), so an entry only expires when the refresh itself has stopped.
     */
    public const UNTIL_REFRESH_SECONDS = 28_800;

    private const PREFIX = 'api-v2:';

    private const BUILD_SECONDS = 60;

    private const WAIT_SECONDS = 20;

    /**
     * The cached answer, or a computed one. Callers that meet a cold key together wait for the first of them, so the
     * database runs the query once; a build that takes longer than the wait no longer holds the others back.
     *
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    public function remember(string $key, int $seconds, Closure $compute): mixed
    {
        try {
            $cached = Cache::get(self::PREFIX . $key);
        } catch (Throwable) {
            return $compute(); // The cache is an optimization: without it the database still answers.
        }

        if ($cached !== null) {
            return $cached;
        }

        try {
            return $this->exclusively($key, fn(): mixed => Cache::get(self::PREFIX . $key) ?? $this->store($key, $seconds, $compute));
        } catch (LockTimeoutException) {
            return $compute();
        }
    }

    /**
     * Computes the answer and replaces the cached one; readers keep the previous answer until then. A build that is
     * already running may have read older data, so it finishes first and is overwritten.
     *
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    public function refresh(string $key, int $seconds, Closure $compute): mixed
    {
        try {
            return $this->exclusively($key, fn(): mixed => $this->store($key, $seconds, $compute));
        } catch (LockTimeoutException) {
            return $this->store($key, $seconds, $compute);
        }
    }

    /**
     * @template T
     * @param Closure(): T $build
     * @return T
     */
    private function exclusively(string $key, Closure $build): mixed
    {
        return Cache::lock(self::PREFIX . $key . ':build', self::BUILD_SECONDS)->block(self::WAIT_SECONDS, $build);
    }

    /**
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    private function store(string $key, int $seconds, Closure $compute): mixed
    {
        $value = $compute();
        Cache::put(self::PREFIX . $key, $value, $seconds);

        return $value;
    }
}

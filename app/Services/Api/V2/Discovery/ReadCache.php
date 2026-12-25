<?php

declare(strict_types=1);

namespace App\Services\Api\V2\Discovery;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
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

    /** Lifetime of the refresh generation: it only has to outlive a build. */
    private const GENERATION_SECONDS = 86_400;

    /** The check of the generation and the write of the answer happen under one short lock. */
    private const PUBLISH_SECONDS = 10;

    /**
     * The cached answer, or a computed one. Callers that meet a cold key together wait for the first of them, so the
     * database runs the query once; a build that takes longer than the wait no longer holds the others back.
     * Every cache call is guarded on its own: when only the cache fails the computed answer is still returned, and
     * $compute runs once per call. Exceptions of $compute pass through unchanged.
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
            $lock = Cache::lock(self::PREFIX . $key . ':build', self::BUILD_SECONDS);
            $lock->block(self::WAIT_SECONDS);
        } catch (Throwable) { // A lock timeout, as well as a store that cannot lock.
            return $compute();
        }

        try {
            return $this->buildUnderLock($key, $seconds, $compute);
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Computes the answer and replaces the cached one; readers keep the previous answer until then. A build that is
     * already running may have read older data: refresh waits for it, and when the wait runs out the new generation
     * stops that build from storing. Fails when the cache refuses the answer, so the caller does not record success.
     *
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    public function refresh(string $key, int $seconds, Closure $compute): mixed
    {
        $lock = Cache::lock(self::PREFIX . $key . ':build', self::BUILD_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            $lock = null;
        }

        try {
            // The order of refreshes is fixed before the answer is read: a later refresh holds a later generation.
            $generation = $this->bumpGeneration($key);
            $value = $compute();

            $this->publish($key, $generation, function () use ($key, $value, $seconds): void {
                if (! Cache::put(self::PREFIX . $key, $value, $seconds)) {
                    throw new RuntimeException("The cache refused the answer of {$key}.");
                }
            });

            return $value;
        } finally {
            $this->release($lock);
        }
    }

    /**
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    private function buildUnderLock(string $key, int $seconds, Closure $compute): mixed
    {
        try {
            $cached = Cache::get(self::PREFIX . $key);
            $generation = $cached === null ? $this->generation($key) : null;
        } catch (Throwable) {
            return $compute();
        }

        if ($cached !== null) {
            return $cached;
        }

        $value = $compute();

        try {
            // A refresh that ran meanwhile holds newer data: this older answer is returned but not stored.
            $this->publish($key, $generation, static function () use ($key, $value, $seconds): void {
                Cache::put(self::PREFIX . $key, $value, $seconds);
            });
        } catch (Throwable) {
            // Storing is an optimization; the answer is already computed.
        }

        return $value;
    }

    private function generation(string $key): mixed
    {
        return Cache::get(self::PREFIX . $key . ':generation');
    }

    private function bumpGeneration(string $key): string
    {
        $generation = Str::uuid()->toString();

        if (! Cache::put(self::PREFIX . $key . ':generation', $generation, self::GENERATION_SECONDS)) {
            throw new RuntimeException("The cache refused the generation of {$key}.");
        }

        return $generation;
    }

    /**
     * Runs $write only while $generation is still the current one. Check and write share one lock, so a refresh that
     * advanced the generation cannot be overwritten between the two; a lock that cannot be taken fails the caller.
     *
     * @param Closure(): void $write
     */
    private function publish(string $key, mixed $generation, Closure $write): void
    {
        $lock = Cache::lock(self::PREFIX . $key . ':publish', self::PUBLISH_SECONDS);
        $lock->block(self::PUBLISH_SECONDS);

        try {
            if ($this->generation($key) === $generation) {
                $write();
            }
        } finally {
            $this->release($lock);
        }
    }

    private function release(?Lock $lock): void
    {
        try {
            $lock?->release();
        } catch (Throwable) {
            // The lock expires by itself after BUILD_SECONDS.
        }
    }
}

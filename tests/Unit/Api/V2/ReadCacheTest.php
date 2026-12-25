<?php

declare(strict_types=1);

namespace Tests\Unit\Api\V2;

use App\Services\Api\V2\Discovery\ReadCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Support\Api\V2\FlakyCacheStore;
use Tests\TestCase;

/** One computation per key: a cold key is built by one caller while the others wait for its answer. */
final class ReadCacheTest extends TestCase
{
    public function test_a_value_is_computed_once_and_then_read(): void
    {
        $calls = 0;
        $compute = static function () use (&$calls): array {
            return ['n' => ++$calls];
        };
        $cache = new ReadCache();

        self::assertSame(['n' => 1], $cache->remember('words', 60, $compute));
        self::assertSame(['n' => 1], $cache->remember('words', 60, $compute));
        self::assertSame(1, $calls);
    }

    public function test_a_caller_that_meets_a_running_build_waits_for_it_and_computes_nothing(): void
    {
        $build = Cache::lock('api-v2:words:build', 60);
        self::assertTrue($build->get());
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use ($build): void {
            Cache::put('api-v2:words', ['built' => 'by the other request'], 60);
            $build->release();
        });

        $value = (new ReadCache())->remember('words', 60, static fn(): array => throw new RuntimeException('computed twice'));

        self::assertSame(['built' => 'by the other request'], $value);
    }

    public function test_a_build_that_never_ends_does_not_block_the_caller_for_ever(): void
    {
        self::assertTrue(Cache::lock('api-v2:words:build', 600)->get());
        Sleep::fake(syncWithCarbon: true);

        self::assertSame(['own'], (new ReadCache())->remember('words', 60, static fn(): array => ['own']));
    }

    public function test_a_failed_build_leaves_the_key_free_for_the_next_caller(): void
    {
        $cache = new ReadCache();

        try {
            $cache->remember('words', 60, static fn(): array => throw new RuntimeException('database down'));
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException $exception) {
            self::assertSame('database down', $exception->getMessage());
        }

        self::assertSame(['ok'], $cache->remember('words', 60, static fn(): array => ['ok']));
    }

    public function test_an_unavailable_cache_store_leaves_the_answer_to_the_database(): void
    {
        Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('Connection refused'));

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static fn(): array => ['live']));
    }

    public function test_refresh_replaces_a_value_that_has_not_expired(): void
    {
        $cache = new ReadCache();
        $cache->remember('words', 60, static fn(): array => ['old']);
        $cache->refresh('words', 60, static fn(): array => ['new']);

        self::assertSame(['new'], $cache->remember('words', 60, static fn(): array => ['newest']));
    }

    public function test_refresh_lets_a_running_build_finish_first_so_older_data_never_overwrites_it(): void
    {
        $build = Cache::lock('api-v2:words:build', 60);
        self::assertTrue($build->get());
        Sleep::fake();
        Sleep::whenFakingSleep(static function () use ($build): void {
            Cache::put('api-v2:words', ['read before the rebuild'], 60);
            $build->release();
        });
        $cache = new ReadCache();

        $cache->refresh('words', 60, static fn(): array => ['read after the rebuild']);

        Sleep::assertSleptTimes(1);
        self::assertSame(['read after the rebuild'], $cache->remember('words', 60, static fn(): array => []));
    }

    public function test_a_failed_refresh_keeps_the_previous_value(): void
    {
        $cache = new ReadCache();
        $cache->remember('words', 60, static fn(): array => ['old']);

        try {
            $cache->refresh('words', 60, static fn(): array => throw new RuntimeException('database down'));
            self::fail('The failure must reach the caller.');
        } catch (RuntimeException) {
            self::assertSame(['old'], $cache->remember('words', 60, static fn(): array => ['new']));
        }
    }

    public function test_a_lock_that_cannot_be_taken_leaves_the_answer_to_the_database_computed_once(): void
    {
        FlakyCacheStore::install()->fail('lock');
        $calls = 0;

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static function () use (&$calls): array {
            ++$calls;

            return ['live'];
        }));
        self::assertSame(1, $calls);
    }

    public function test_a_failing_read_under_the_lock_leaves_the_answer_to_the_database_computed_once(): void
    {
        // The first read (cold key) passes; the second one, under the lock, throws.
        FlakyCacheStore::install()->fail('get', 'api-v2:words', 'throw', 1);
        $calls = 0;

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static function () use (&$calls): array {
            ++$calls;

            return ['live'];
        }));
        self::assertSame(1, $calls);
    }

    public function test_a_failing_write_returns_the_computed_answer_computed_once(): void
    {
        FlakyCacheStore::install()->fail('put', 'api-v2:words');
        $calls = 0;

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static function () use (&$calls): array {
            ++$calls;

            return ['live'];
        }));
        self::assertSame(1, $calls);
    }

    public function test_a_refused_write_returns_the_computed_answer_computed_once(): void
    {
        FlakyCacheStore::install()->fail('put', 'api-v2:words', 'refuse');
        $calls = 0;

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static function () use (&$calls): array {
            ++$calls;

            return ['live'];
        }));
        self::assertSame(1, $calls);
    }

    public function test_a_failing_lock_release_does_not_fail_the_request(): void
    {
        FlakyCacheStore::install()->fail('release');

        self::assertSame(['live'], (new ReadCache())->remember('words', 60, static fn(): array => ['live']));
    }

    public function test_a_failure_of_compute_passes_through_when_the_cache_is_also_failing(): void
    {
        FlakyCacheStore::install()->fail('release');

        $this->expectExceptionMessage('database down');
        (new ReadCache())->remember('words', 60, static fn(): array => throw new RuntimeException('database down'));
    }

    public function test_refresh_fails_when_the_cache_refuses_the_answer_and_keeps_the_previous_one(): void
    {
        $store = FlakyCacheStore::install();
        $cache = new ReadCache();
        $cache->remember('words', 60, static fn(): array => ['old']);
        // skip: 1 lets the generation write (the first put of this key family) through; the answer write is the one refused.
        $store->fail('put', 'api-v2:words', 'refuse', 1);

        try {
            $cache->refresh('words', 60, static fn(): array => ['new']);
            self::fail('A refused write must fail the refresh.');
        } catch (RuntimeException $exception) {
            self::assertSame('The cache refused the answer of words.', $exception->getMessage());
            self::assertSame(['old'], Cache::get('api-v2:words'));
        }
    }

    public function test_a_refresh_that_a_later_refresh_has_superseded_does_not_overwrite_the_newer_answer(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $cache = new ReadCache();

        // Refresh A read older data and stalls; refresh B starts meanwhile, waits out the lock, and stores the newer answer.
        $older = $cache->refresh('words', 60, static function () use ($cache): array {
            $cache->refresh('words', 60, static fn(): array => ['newer']);

            return ['older'];
        });

        self::assertSame(['older'], $older);
        self::assertSame(['newer'], Cache::get('api-v2:words'));
    }

    public function test_a_build_that_started_before_a_refresh_does_not_overwrite_the_refreshed_answer(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $cache = new ReadCache();

        // The old builder holds the lock; the refresh waits out the 20 s, stores, and the builder resumes afterwards.
        $answer = $cache->remember('words', 60, static function () use ($cache): array {
            $cache->refresh('words', 60, static fn(): array => ['refreshed']);

            return ['older'];
        });

        self::assertSame(['older'], $answer);
        self::assertSame(['refreshed'], Cache::get('api-v2:words'));
    }
}

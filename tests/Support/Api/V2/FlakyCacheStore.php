<?php

declare(strict_types=1);

namespace Tests\Support\Api\V2;

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** An in-memory cache store that fails chosen calls: an exception or a refused write, for one operation and key. */
final class FlakyCacheStore extends ArrayStore
{
    /** @var list<array{op: string, needle: string, mode: string, skip: int}> */
    private array $rules = [];

    /** Makes it the default store of the test. */
    public static function install(): self
    {
        $store = new self();
        Cache::extend('flaky', static fn() => Cache::repository($store));
        config(['cache.stores.flaky' => ['driver' => 'flaky'], 'cache.default' => 'flaky']);
        Cache::forgetDriver('flaky');

        return $store;
    }

    /** @param 'get'|'put'|'forget'|'lock'|'release' $op @param 'throw'|'refuse' $mode refuse = put or forget answers false and changes nothing; $skip = matching calls that still succeed first */
    public function fail(string $op, string $needle = '', string $mode = 'throw', int $skip = 0): self
    {
        $this->rules[] = ['op' => $op, 'needle' => $needle, 'mode' => $mode, 'skip' => $skip];

        return $this;
    }

    /** The store works again. */
    public function heal(): void
    {
        $this->rules = [];
    }

    /** Applies the rules of one operation; true when the write must be refused. */
    public function hit(string $op, string $key): bool
    {
        foreach ($this->rules as $index => $rule) {
            if ($rule['op'] === $op && str_contains($key, $rule['needle'])) {
                if ($rule['skip'] > 0) {
                    --$this->rules[$index]['skip'];

                    continue;
                }

                if ($rule['mode'] === 'refuse') {
                    return true;
                }

                throw new RuntimeException("Connection refused ({$op} {$key})");
            }
        }

        return false;
    }

    public function get($key)
    {
        $this->hit('get', $key);

        return parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        return $this->hit('put', $key) ? false : parent::put($key, $value, $seconds);
    }

    public function forget($key)
    {
        return $this->hit('forget', $key) ? false : parent::forget($key);
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->hit('lock', $name);

        return new FlakyCacheLock($this, $name, $seconds, $owner);
    }
}

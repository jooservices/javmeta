<?php

declare(strict_types=1);

namespace Tests\Support\Api\V2;

use Illuminate\Cache\ArrayLock;

/** The lock of FlakyCacheStore: releasing it can fail like a lost Redis connection. */
final class FlakyCacheLock extends ArrayLock
{
    public function release()
    {
        $this->store->hit('release', $this->name);

        return parent::release();
    }
}

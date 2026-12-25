<?php

declare(strict_types=1);

namespace App\Services\Api\V2\Catalogue;

use App\Repositories\ReadModels\ReadModelInputs;
use App\Repositories\ReadModels\ReadModelRefresher;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Keeps the search tables and the cached answers built from them current, and does nothing while the catalogue stands still. */
final class ReadModelRefresh
{
    /** The tables are rebuilt after this time even without a known change; ReadCache::UNTIL_REFRESH_SECONDS is longer. */
    public const MAX_AGE_SECONDS = 21_600;

    private const BUILT_FROM = 'api-v2:read-models:built-from';

    public function __construct(
        private readonly ReadModelInputs $inputs,
        private readonly ReadModelRefresher $refresher,
        private readonly CatalogueWarmer $warmer,
    ) {}

    /** @return array<string, int>|null rows per rebuilt table, null when there was nothing to do */
    public function run(bool $force = false): ?array
    {
        // Read before the rebuild: a write during it then counts as a change for the next run.
        $inputs = $this->inputs->fingerprint();

        if (! $force && $inputs !== null && Cache::get(self::BUILT_FROM) === $inputs) {
            $this->refresher->confirm();

            return null;
        }

        // Forgotten while the rebuild runs: a failure of it or of the warming then leaves no marker that skips the retry.
        Cache::forget(self::BUILT_FROM);

        // forget() answers false for a marker that was never there as well as for one that could not be deleted: only a marker
        // that is still readable is a failure, and then nothing is rebuilt.
        if (Cache::get(self::BUILT_FROM) !== null) {
            throw new RuntimeException('The read-model marker could not be removed; nothing was rebuilt.');
        }

        $rows = $this->refresher->refresh();
        $this->warmer->warm();

        // Only now: a run that failed half way is repeated.
        if ($inputs !== null) {
            Cache::put(self::BUILT_FROM, $inputs, self::MAX_AGE_SECONDS);
        }

        return $rows;
    }
}

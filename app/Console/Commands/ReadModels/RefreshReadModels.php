<?php

declare(strict_types=1);

namespace App\Console\Commands\ReadModels;

use App\Repositories\ReadModels\ReadModelRefresher;
use App\Services\Api\V2\Catalogue\CatalogueWarmer;
use Illuminate\Console\Command;
use RuntimeException;

final class RefreshReadModels extends Command
{
    protected $signature = 'xcrawler:read-models:refresh';

    protected $description = 'Rebuild the search tables of the UI API from the catalogue (atomic swap, one run at a time) and warm its cached lists';

    public function handle(ReadModelRefresher $refresher, CatalogueWarmer $warmer): int
    {
        try {
            $rows = $refresher->refresh();
            $warmer->warm();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($rows as $table => $count) {
            $this->line("{$table}: {$count} rows");
        }

        return self::SUCCESS;
    }
}

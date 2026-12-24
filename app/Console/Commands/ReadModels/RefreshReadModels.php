<?php

declare(strict_types=1);

namespace App\Console\Commands\ReadModels;

use App\Services\Api\V2\Catalogue\ReadModelRefresh;
use Illuminate\Console\Command;
use RuntimeException;

final class RefreshReadModels extends Command
{
    protected $signature = 'xcrawler:read-models:refresh {--force : Rebuild even when the catalogue did not change}';

    protected $description = 'Rebuild the search tables of the UI API from the catalogue (atomic swap, one run at a time) and warm its cached lists';

    public function handle(ReadModelRefresh $refresh): int
    {
        try {
            $rows = $refresh->run((bool) $this->option('force'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($rows === null) {
            $this->line('The catalogue did not change since the last rebuild; nothing to do.');

            return self::SUCCESS;
        }

        foreach ($rows as $table => $count) {
            $this->line("{$table}: {$count} rows");
        }

        return self::SUCCESS;
    }
}

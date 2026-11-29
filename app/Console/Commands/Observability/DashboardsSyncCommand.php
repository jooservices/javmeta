<?php

declare(strict_types=1);

namespace App\Console\Commands\Observability;

use App\Services\Observability\ObservabilityImporter;
use Illuminate\Console\Command;
use Throwable;

final class DashboardsSyncCommand extends Command
{
    protected $signature = 'observability:dashboards:sync {--dry-run : Show the plan without contacting OpenObserve}';

    protected $description = 'Create or update the committed OpenObserve dashboards (deploy/observability/dashboards) and leave alerts untouched.';

    public function handle(ObservabilityImporter $importer): int
    {
        try {
            $result = $importer->syncDashboards((bool) $this->option('dry-run'));
        } catch (Throwable $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        if ($result['dry_run']) {
            $this->components->info(sprintf('Dry run: would upsert %d dashboards.', $result['dashboards']));

            return self::SUCCESS;
        }

        $this->components->info(sprintf('Synced %d dashboards (created %d, updated %d).', $result['dashboards'], $result['created'], $result['updated']));

        return self::SUCCESS;
    }
}

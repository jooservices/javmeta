<?php

declare(strict_types=1);

namespace App\Console\Commands\Observability;

use App\Services\Observability\ObservabilityImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ImportCommand extends Command
{
    protected $signature = 'observability:import'
        . ' {--dry-run : Print what would be sent without contacting OpenObserve}'
        . ' {--verify : Compare the live OpenObserve installation against committed definitions without writing}'
        . ' {--strict : Fail when an alert could not be created because its stream does not exist yet}';

    protected $aliases = ['obs:import-alerts'];

    protected $description = 'Import or verify versioned dashboards and alert rules in OpenObserve.';

    public function handle(ObservabilityImporter $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $verify = (bool) $this->option('verify');
        if ($dryRun && $verify) {
            $this->components->error('Options --dry-run and --verify cannot be used together.');

            return self::FAILURE;
        }

        if ($verify) {
            return $this->runVerify($importer);
        }

        try {
            $result = $importer->import($dryRun);
        } catch (Throwable $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        if ($result['dry_run']) {
            $this->renderDryRun($result);

            return self::SUCCESS;
        }

        return $this->renderImportResult($result);
    }

    private function runVerify(ObservabilityImporter $importer): int
    {
        try {
            $report = $importer->verify();
        } catch (Throwable $error) {
            Log::error('OpenObserve observability verification failed.', [
                'error' => $error->getMessage(),
            ]);
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        if ($report['ok']) {
            $this->components->info(sprintf(
                'Verified %d dashboards and %d alerts: all present, enabled, and routed.',
                $report['dashboards_expected'],
                $report['alerts_expected'],
            ));

            return self::SUCCESS;
        }

        Log::error('OpenObserve observability verification failed.', [
            'missing_dashboards' => $report['missing_dashboards'],
            'missing_rules' => $report['missing_rules'],
            'disabled_rules' => $report['disabled_rules'],
            'unrouted_rules' => $report['unrouted_rules'],
            'placeholder_destinations' => $report['placeholder_destinations'],
        ]);
        $this->renderVerifyFailures($report);

        return self::FAILURE;
    }

    /** @param array<string, mixed> $result */
    private function renderDryRun(array $result): void
    {
        /** @var array{templates: list<array{name: string, severity: string}>, destinations: list<array{name: string, template: string, url: string}>, dashboards: list<array{title: string, file: string}>, alerts: list<array{name: string, file: string, stream_type: string, stream_name: string, destinations: list<string>, enabled: bool}>} $plan */
        $plan = $result['plan'];

        $this->components->info(sprintf(
            'Dry run: would upsert %d templates, %d destinations, %d dashboards, and %d alerts (no requests sent).',
            count($plan['templates']),
            count($plan['destinations']),
            $result['dashboards'],
            $result['alerts'],
        ));

        foreach ($plan['templates'] as $template) {
            $this->line(sprintf('  template: %s (severity=%s)', $template['name'], $template['severity']));
        }
        foreach ($plan['destinations'] as $destination) {
            $this->line(sprintf(
                '  destination: %s -> %s (template=%s)',
                $destination['name'],
                $destination['url'],
                $destination['template'],
            ));
        }
        foreach ($plan['dashboards'] as $dashboard) {
            $this->line(sprintf('  dashboard: %s (%s)', $dashboard['title'], $dashboard['file']));
        }
        foreach ($plan['alerts'] as $alert) {
            $this->line(sprintf(
                '  alert: %s (stream=%s:%s, destinations=%s, enabled=%s)',
                $alert['name'],
                $alert['stream_type'],
                $alert['stream_name'],
                implode(',', $alert['destinations']),
                $alert['enabled'] ? 'true' : 'false',
            ));
        }
    }

    /** @param array<string, mixed> $result */
    private function renderImportResult(array $result): int
    {
        $pending = $result['alerts_pending'];
        if (! $result['changed'] && $pending === []) {
            $this->components->info(sprintf(
                'No changes: %d dashboards and %d alerts are already up to date.',
                $result['dashboards'],
                $result['alerts'],
            ));

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Imported %d dashboards and %d alerts'
            . ' (created %d dashboards, %d alerts; updated %d dashboards, %d alerts; unchanged %d dashboards, %d alerts).',
            $result['dashboards'],
            $result['alerts'],
            $result['dashboards_created'],
            $result['alerts_created'],
            $result['dashboards_updated'],
            $result['alerts_updated'],
            $result['dashboards_unchanged'],
            $result['alerts_unchanged'],
        ));

        if ($pending !== []) {
            $this->components->warn(
                'Alerts pending until their metric stream receives data (rerun after the first metrics publish): '
                . implode(', ', $pending),
            );

            if ((bool) $this->option('strict')) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{
     *     missing_dashboards: list<string>,
     *     missing_rules: list<string>,
     *     disabled_rules: list<string>,
     *     unrouted_rules: list<array{rule: string, reason: string}>,
     *     placeholder_destinations: list<array{destination: string, reason: string}>
     * }  $report
     */
    private function renderVerifyFailures(array $report): void
    {
        $this->components->error('OpenObserve observability verification failed.');

        if ($report['missing_dashboards'] !== []) {
            $this->line('Missing dashboards: ' . implode(', ', $report['missing_dashboards']));
        }
        if ($report['missing_rules'] !== []) {
            $this->line('Missing rules: ' . implode(', ', $report['missing_rules']));
        }
        if ($report['disabled_rules'] !== []) {
            $this->line('Disabled rules: ' . implode(', ', $report['disabled_rules']));
        }
        if ($report['unrouted_rules'] !== []) {
            $this->line('Unrouted rules:');
            foreach ($report['unrouted_rules'] as $item) {
                $this->line(sprintf('  - %s: %s', $item['rule'], $item['reason']));
            }
        }
        if ($report['placeholder_destinations'] !== []) {
            $this->line('Placeholder destinations:');
            foreach ($report['placeholder_destinations'] as $item) {
                $this->line(sprintf('  - %s: %s', $item['destination'], $item['reason']));
            }
        }
    }
}

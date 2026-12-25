<?php

declare(strict_types=1);

use App\Services\Health\SchedulerHeartbeat;
use App\Services\Settings\SettingsService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('report:send')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->onFailure(static function (): void {
        Log::error('Scheduled command failed.', ['command' => 'report:send']);
    });

// E2E switches its SQLite bootstrap connection to the namespaced PostgreSQL database in setUp.
$settings = null;
if (! empty(config('app.key')) && (! app()->runningUnitTests() || app()->resolved(SettingsService::class))) {
    $settings = app(SettingsService::class);
}

Schedule::command('report:send-daily')
    ->dailyAt((string) ($settings?->get('report.daily_time') ?? config('javmeta_report.daily_time', '08:00')))
    ->timezone((string) ($settings?->get('report.daily_timezone') ?? config('javmeta_report.daily_timezone', 'America/Mexico_City')))
    ->withoutOverlapping()
    ->onOneServer()
    ->onFailure(static function (): void {
        Log::error('Scheduled command failed.', ['command' => 'report:send-daily']);
    });

Schedule::command('reports:field-conflicts')->hourly()->withoutOverlapping()
    ->onFailure(static function (): void {
        Log::error('Scheduled command failed.', ['command' => 'reports:field-conflicts']);
    });

if ((bool) ($settings?->get('report.legacy_hourly_enabled') ?? config('javmeta_report.legacy_hourly_enabled', false))
    && ! (bool) ($settings?->get('report.enabled') ?? config('javmeta_report.enabled', true))) {
    Schedule::command('javmeta:hourly-report')->hourly()->withoutOverlapping()
        ->onFailure(static function (): void {
            Log::error('Scheduled command failed.', ['command' => 'javmeta:hourly-report']);
        });
}

if (! app()->runningUnitTests()) {
    $scheduleCommand = static function (string $command, array $parameters = []): Event {
        $commandName = explode(' ', trim($command), 2)[0];

        return Schedule::command($command, $parameters)
            ->onFailure(static function () use ($commandName): void {
                Log::error('Scheduled command failed.', ['command' => $commandName]);
            });
    };

    Schedule::call(static function (): void {
        app(SchedulerHeartbeat::class)->beat();
    })->everyMinute()->name('javmeta:scheduler-heartbeat');

    $scheduleCommand('crawler:sync-sources')->everyFifteenMinutes();
    $scheduleCommand('crawler:reclaim')->everyMinute();
    $scheduleCommand('crawler:seed')->everyMinute();
    $scheduleCommand('crawler:feed-pool --scheduled')->everyFiveSeconds()->withoutOverlapping();
    $scheduleCommand('horizon:reconcile-workers')->everyMinute()->withoutOverlapping();
    $scheduleCommand('node:egress-probe')->everyTwoMinutes()->withoutOverlapping();
    $scheduleCommand('obs:publish-metrics')->everyMinute();
    $scheduleCommand('alerts:evaluate')->everyMinute()->withoutOverlapping();
    $scheduleCommand('node:sample')->everyMinute();
    $scheduleCommand('javmeta:backup-status', ['--lenient'])->everyMinute()->when(static fn(): bool => (bool) config('backup.monitoring_enabled'));
    $scheduleCommand('crawler:recrawl-incomplete')->hourly()->withoutOverlapping();
    $scheduleCommand('search:backfill-embeddings')->hourly()->withoutOverlapping();
    $scheduleCommand('crawler:watchdog')->everyFiveMinutes();
    $scheduleCommand('crawler:browser-housekeeping')->everyFiveMinutes()->withoutOverlapping();
    $scheduleCommand('crawler:prune-fetch-attempts')->daily()->withoutOverlapping();
    $scheduleCommand('crawler:stats-rollup')->hourly()->withoutOverlapping();
    $scheduleCommand('crawler:source-health')->dailyAt('04:00')->withoutOverlapping(120)->runInBackground();
    // Coverage of each source: one page per source once a week, then the counts once a day; readers take the stored result.
    $scheduleCommand('crawler:measure-catalog-sizes')->weeklyOn(0, '04:45')->withoutOverlapping(120)->runInBackground();
    $scheduleCommand('crawler:catalog-coverage --refresh')->dailyAt('05:30')->withoutOverlapping(120)->runInBackground();
    $scheduleCommand('staging:readiness --report-only')->hourly()->withoutOverlapping();
    $scheduleCommand('telegram:poll')->everyMinute()->withoutOverlapping();
    $scheduleCommand('library:scan')->hourly()->withoutOverlapping();
    $scheduleCommand('ai:warm')->everyFifteenMinutes()->withoutOverlapping();
    $scheduleCommand('follows:notify')->everyFiveMinutes()->withoutOverlapping();
    // UI API (v2): the search tables are rebuilt from the catalogue every 20 minutes.
    $scheduleCommand('xcrawler:read-models:refresh')->cron('*/20 * * * *')->withoutOverlapping();
    // Heal OpenObserve dashboard/alert drift daily, then verify and log any remaining drift.
    $scheduleCommand('observability:import')->dailyAt('02:00')->withoutOverlapping(120)->runInBackground();
    $scheduleCommand('observability:import --verify')->dailyAt('02:30')->withoutOverlapping(120)->runInBackground();
}

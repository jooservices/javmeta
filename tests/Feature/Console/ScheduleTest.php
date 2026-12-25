<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use App\Observability\ObservabilityEmitter;
use App\Services\Health\StartupCommandGate;
use App\Services\Settings\SettingsService;
use JOOservices\LaravelConfig\Testing\FakeConfigStore;
use Symfony\Component\Console\Input\StringInput;
use Tests\Support\StartupHealthTestFixture;
use Tests\TestCase;

final class ScheduleTest extends TestCase
{
    public function test_crawler_and_observability_schedule_has_the_expected_commands_and_frequencies(): void
    {
        $scheduled = [];
        $heartbeatEvents = [];
        $events = $this->registeredEvents();
        foreach ($events as $event) {
            if ($event instanceof CallbackEvent) {
                $heartbeatEvents[] = $event;
                continue;
            }

            $suffix = '';
            if (str_contains((string) $event->command, '--status-only')) {
                $suffix = ' --status-only';
            } elseif (str_contains((string) $event->command, '--verify')) {
                $suffix = ' --verify';
            }

            $key = $this->commandNameOf($event) . $suffix;
            $scheduled[$key] = $event;
        }

        $actualFrequencies = [];
        foreach ($scheduled as $command => $event) {
            $actualFrequencies[$command] = $event->expression;
        }
        ksort($actualFrequencies);

        $expectedFrequencies = [
            'ai:warm' => '*/15 * * * *',
            'alerts:evaluate' => '* * * * *',
            'crawler:browser-housekeeping' => '*/5 * * * *',
            'crawler:catalog-coverage' => '30 5 * * *',
            'crawler:feed-pool' => '* * * * *',
            'crawler:measure-catalog-sizes' => '45 4 * * 0',
            'crawler:prune-fetch-attempts' => '0 0 * * *',
            'crawler:reclaim' => '* * * * *',
            'crawler:recrawl-incomplete' => '0 * * * *',
            'crawler:seed' => '* * * * *',
            'crawler:source-health' => '0 4 * * *',
            'crawler:stats-rollup' => '0 * * * *',
            'crawler:sync-sources' => '*/15 * * * *',
            'crawler:watchdog' => '*/5 * * * *',
            'follows:notify' => '*/5 * * * *',
            'horizon:reconcile-workers' => '* * * * *',
            'javmeta:backup-status' => '* * * * *',
            'library:scan' => '0 * * * *',
            'node:egress-probe' => '*/2 * * * *',
            'node:sample' => '* * * * *',
            'obs:publish-metrics' => '* * * * *',
            'observability:import' => '0 2 * * *',
            'observability:import --verify' => '30 2 * * *',
            'report:send' => '* * * * *',
            'report:send-daily' => '0 8 * * *',
            'reports:field-conflicts' => '0 * * * *',
            'reports:field-conflicts' => '0 * * * *',
            'search:backfill-embeddings' => '0 * * * *',
            'staging:readiness' => '0 * * * *',
            'telegram:poll' => '* * * * *',
            'xcrawler:read-models:refresh' => '*/20 * * * *',
        ];

        $this->assertCount(count($expectedFrequencies) + 1, $events);
        $this->assertCount(1, $heartbeatEvents);
        $this->assertSame('javmeta:scheduler-heartbeat', $heartbeatEvents[0]->description);
        $this->assertSame('* * * * *', $heartbeatEvents[0]->expression);
        $this->assertSame($expectedFrequencies, $actualFrequencies);
        $this->assertTrue($scheduled['crawler:prune-fetch-attempts']->withoutOverlapping);
        $this->assertTrue($scheduled['alerts:evaluate']->withoutOverlapping);
        $this->assertTrue($scheduled['crawler:stats-rollup']->withoutOverlapping);
        $this->assertTrue($scheduled['crawler:feed-pool']->withoutOverlapping);
        $this->assertSame(5, $scheduled['crawler:feed-pool']->repeatSeconds);
        $this->assertTrue($scheduled['crawler:recrawl-incomplete']->withoutOverlapping);
        $this->assertTrue($scheduled['report:send']->withoutOverlapping);
        $this->assertTrue($scheduled['report:send']->onOneServer);
        $this->assertTrue($scheduled['report:send-daily']->withoutOverlapping);
        $this->assertTrue($scheduled['report:send-daily']->onOneServer);
        $this->assertSame('America/Mexico_City', $scheduled['report:send-daily']->timezone);
        $this->assertTrue($scheduled['observability:import']->withoutOverlapping);
        $this->assertTrue($scheduled['observability:import --verify']->withoutOverlapping);
        $this->assertTrue($scheduled['search:backfill-embeddings']->withoutOverlapping);
        $this->assertTrue($scheduled['staging:readiness']->withoutOverlapping);
        foreach ($events as $event) {
            if (! str_contains((string) $event->command, 'report:send')) {
                $this->assertFalse($event->onOneServer);
            }
        }
    }

    public function test_feed_pool_schedule_polls_at_five_seconds_independent_of_the_current_database_interval(): void
    {
        $settings = new SettingsService(new FakeConfigStore(), app(\App\Services\Settings\JsonShapeValidator::class), app(\App\Services\Api\ResponseCacheEpoch::class));
        $this->app->instance(SettingsService::class, $settings);
        $previousEnvironment = app('env');
        app()->instance('env', 'local');
        try {
            foreach ([5, 60] as $interval) {
                $settings->set('queue.feed_interval_seconds', $interval);
                $this->app->instance(Schedule::class, new Schedule());
                ScheduleFacade::clearResolvedInstance(Schedule::class);
                require base_path('routes/console.php');

                $feed = collect(app(Schedule::class)->events())
                    ->first(static fn($event): bool => str_contains((string) $event->command, 'crawler:feed-pool'));

                $this->assertNotNull($feed, "Feed pool schedule was not registered for {$interval} seconds.");
                $this->assertSame(5, $feed->repeatSeconds);
                $this->assertSame('* * * * *', $feed->expression);
                $this->assertStringContainsString('--scheduled', (string) $feed->command);
            }
        } finally {
            app()->instance('env', $previousEnvironment);
        }
    }

    public function test_backup_status_is_scheduled_only_while_backup_monitoring_is_enabled(): void
    {
        $backupStatus = static fn(array $events) => collect($events)
            ->first(static fn($event): bool => str_contains((string) $event->command, 'javmeta:backup-status'));

        config(['backup.monitoring_enabled' => false]);
        $event = $backupStatus($this->registeredEvents());
        self::assertNotNull($event);
        self::assertSame('* * * * *', $event->expression);
        self::assertFalse($event->filtersPass($this->app));

        config(['backup.monitoring_enabled' => true]);
        $event = $backupStatus($this->registeredEvents());
        self::assertNotNull($event);
        self::assertTrue($event->filtersPass($this->app));
    }

    public function test_legacy_hourly_report_is_disabled_by_default_and_while_periodic_is_enabled(): void
    {
        $settings = new SettingsService(new FakeConfigStore(), app(\App\Services\Settings\JsonShapeValidator::class), app(\App\Services\Api\ResponseCacheEpoch::class));
        $settings->set('report.legacy_hourly_enabled', true);
        $settings->set('report.enabled', true);
        $this->app->instance(SettingsService::class, $settings);

        $events = $this->registeredEvents();
        self::assertNull(collect($events)->first(static fn($event): bool => str_contains((string) $event->command, 'javmeta:hourly-report')));

        $settings->set('report.enabled', false);
        $events = $this->registeredEvents();
        $legacy = collect($events)->first(static fn($event): bool => str_contains((string) $event->command, 'javmeta:hourly-report'));
        self::assertNotNull($legacy);
        self::assertSame('0 * * * *', $legacy->expression);
        self::assertTrue($legacy->withoutOverlapping);
    }

    public function test_daily_report_schedule_uses_saved_time_and_timezone(): void
    {
        $settings = new SettingsService(new FakeConfigStore(), app(\App\Services\Settings\JsonShapeValidator::class), app(\App\Services\Api\ResponseCacheEpoch::class));
        $settings->set('report.daily_time', '09:15');
        $settings->set('report.daily_timezone', 'UTC');
        $this->app->instance(SettingsService::class, $settings);

        $daily = collect($this->registeredEvents())
            ->first(static fn($event): bool => str_contains((string) $event->command, 'report:send-daily'));

        self::assertNotNull($daily);
        self::assertSame('15 9 * * *', $daily->expression);
        self::assertSame('UTC', $daily->timezone);
    }

    public function test_every_scheduled_command_string_is_accepted_by_the_artisan_kernel(): void
    {
        $events = $this->registeredEvents();
        $commands = app(Kernel::class)->all();
        $commandEvents = array_filter($events, static fn($event): bool => ! $event instanceof CallbackEvent);

        $this->assertNotEmpty($commandEvents);
        foreach ($commandEvents as $event) {
            $matchedCommand = preg_match('/artisan[\'\"]?\s+([^\s\'\"]+)(.*)$/', (string) $event->command, $matches);
            $this->assertSame(1, $matchedCommand, (string) $event->command);

            $commandName = $matches[1];
            $command = $commands[$commandName] ?? null;
            $this->assertInstanceOf(Command::class, $command, $commandName);

            $input = new StringInput(trim($matches[2]));
            $input->bind($command->getDefinition());
            $parameters = $this->parametersFrom($input, $command);
            $parameters['--help'] = true;

            $this->assertSame(0, Artisan::call($commandName, $parameters), $commandName);
        }
    }

    public function test_scheduled_command_failures_are_logged_but_successes_are_not(): void
    {
        $commandEvents = array_filter(
            $this->registeredEvents(),
            static fn($event): bool => ! $event instanceof CallbackEvent,
        );
        $expectedCommands = [];
        foreach ($commandEvents as $event) {
            preg_match('/artisan[\'"]?\s+([^\s\'"]+)/', (string) $event->command, $matches);
            $expectedCommands[] = $matches[1] ?? '';
        }
        $remainingCommands = $expectedCommands;

        Log::shouldReceive('error')
            ->times(count($commandEvents))
            ->withArgs(static function (string $message, array $context) use (&$remainingCommands): bool {
                $expectedCommand = array_shift($remainingCommands);

                return $message === 'Scheduled command failed.'
                    && $expectedCommand !== null
                    && ($context['command'] ?? null) === $expectedCommand;
            })
            ->andReturnNull();

        foreach ($commandEvents as $event) {
            $event->finish($this->app, 0);
            $event->finish($this->app, 1);
        }
    }

    /** @return list<\Illuminate\Console\Scheduling\Event> */

    public function test_ac2_no_scheduled_command_is_refused_while_only_elasticsearch_is_down(): void
    {
        $fixture = StartupHealthTestFixture::bind(['elasticsearch' => false]);
        $gate = new StartupCommandGate($fixture['health'], app(ObservabilityEmitter::class));

        $commands = [];
        foreach ($this->registeredEvents() as $event) {
            if ($event instanceof CallbackEvent) {
                continue;
            }
            $commands[] = $this->commandNameOf($event);
        }

        $this->assertNotEmpty($commands);
        foreach (array_unique($commands) as $command) {
            $gate->handle($command);
        }
        $this->assertSame(0, $fixture['probes']['elasticsearch']->calls);
    }

    public function test_ac5_the_hourly_readiness_run_reports_the_verdict_without_failing(): void
    {
        $readiness = array_values(array_filter(
            $this->registeredEvents(),
            static fn(object $event): bool => str_contains((string) $event->command, 'staging:readiness'),
        ));

        $this->assertCount(1, $readiness);
        $this->assertStringContainsString('--report-only', (string) $readiness[0]->command);
        $this->assertSame('0 * * * *', $readiness[0]->expression);
        $this->assertTrue($readiness[0]->withoutOverlapping);
    }

    public function test_observability_provisioning_and_verify_schedules_are_registered_and_log_failures(): void
    {
        $events = array_values(array_filter(
            $this->registeredEvents(),
            static fn(object $event): bool => ! $event instanceof CallbackEvent
                && str_contains((string) $event->command, 'observability:import'),
        ));

        $provision = array_values(array_filter(
            $events,
            static fn(Event $event): bool => ! str_contains((string) $event->command, '--verify'),
        ));
        $verify = array_values(array_filter(
            $events,
            static fn(Event $event): bool => str_contains((string) $event->command, '--verify'),
        ));

        $this->assertCount(1, $provision);
        $this->assertSame('0 2 * * *', $provision[0]->expression);
        $this->assertTrue($provision[0]->withoutOverlapping);
        $this->assertSame(120, $provision[0]->expiresAt);
        $this->assertTrue($provision[0]->runInBackground);

        $this->assertCount(1, $verify);
        $this->assertStringContainsString('--verify', (string) $verify[0]->command);
        $this->assertSame('30 2 * * *', $verify[0]->expression);
        $this->assertTrue($verify[0]->withoutOverlapping);
        $this->assertSame(120, $verify[0]->expiresAt);
        $this->assertTrue($verify[0]->runInBackground);

        Log::shouldReceive('error')
            ->twice()
            ->with('Scheduled command failed.', ['command' => 'observability:import'])
            ->andReturnNull();

        $provision[0]->finish($this->app, 0);
        $provision[0]->finish($this->app, 1);
        $verify[0]->finish($this->app, 0);
        $verify[0]->finish($this->app, 1);
    }


    private function commandNameOf(Event $event): string
    {
        $this->assertSame(1, preg_match('/artisan[\'"]?\s+[\'"]?([^\s\'"]+)/', (string) $event->command, $matches), (string) $event->command);

        return $matches[1];
    }

    private function registeredEvents(): array
    {
        $previousEnvironment = app('env');
        app()->instance('env', 'local');
        $this->app->instance(Schedule::class, new Schedule());
        ScheduleFacade::clearResolvedInstance(Schedule::class);

        try {
            require base_path('routes/console.php');
        } finally {
            app()->instance('env', $previousEnvironment);
        }

        return app(Schedule::class)->events();
    }

    /** @return array<string, mixed> */
    private function parametersFrom(StringInput $input, Command $command): array
    {
        $parameters = [];
        $definition = $command->getDefinition();

        foreach ($input->getArguments() as $name => $value) {
            if ($value !== $definition->getArgument($name)->getDefault()) {
                $parameters[$name] = $value;
            }
        }

        foreach ($input->getOptions() as $name => $value) {
            if ($value !== $definition->getOption($name)->getDefault()) {
                $parameters['--' . $name] = $value;
            }
        }

        return $parameters;
    }
}

<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\AlertNotifier;
use App\Contracts\ReportChannel;
use App\Http\Middleware\EnsureSuperAdministrator;
use App\Http\Middleware\GuestSafeStatusResponse;
use App\Logging\ArrayLogStore;
use App\Events\DownloadLinkSearchUpdated;
use App\Events\SourceCircuitOpened;
use App\Listeners\DisconnectIdlePostgresConnections;
use App\Listeners\TrackWorkerJobCompletion;
use App\Listeners\Nodes\NodeEnrollmentSubscriber;
use App\Listeners\RecordDownloadLinkSearchUpdate;
use App\Listeners\SendSourceCircuitAlert;
use App\Listeners\WorkerBusyStateListener;
use App\Notifications\ActivityLogAlertNotifier;
use App\Notifications\CompositeAlertNotifier;
use App\Notifications\TelegramAlertNotifier;
use App\Observability\ObservabilityEmitter;
use App\Support\InsecureDefaults;
use App\Observability\OpenObserveClient;
use App\Observability\TelemetrySanitizer;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertChannelDispatcher;
use App\Services\Alerts\AlertSnapshotReader;
use App\Services\Alerts\DatabaseAlertSnapshotReader;
use App\Services\Alerts\TelegramAlertChannel;
use App\Services\Alerts\WebhookAlertChannel;
use App\Services\Crawl\MovieDraftSink;
use App\Services\Crawl\PerformerDraftSink;
use App\Services\Merge\ConflictPolicy;
use App\Services\Merge\SourcePriorityConflictPolicy;
use App\Services\Normalize\Normalizers\DefaultSourceNormalizer;
use App\Services\Normalize\Normalizers\JavbtcSourceNormalizer;
use App\Services\Normalize\Normalizers\JableSourceNormalizer;
use App\Services\Normalize\SourceNormalizerRegistry;
use App\Services\Persist\MoviePersister;
use App\Services\Persist\PerformerPersister;
use App\Services\Observability\NodeEgressProbe;
use App\Services\Ui\UiLoginStateRecorder;
use App\Services\Workers\WorkerIdleTracker;
use App\Services\Report\ProcWorkerProcessSource;
use App\Services\Report\WorkerProcessSource;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\ServiceProvider;
use JOOservices\LaravelLogging\Contracts\LogStoreInterface;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->singleton(WorkerIdleTracker::class);
        // UI API (v2) limits per client address. Registered when the limiter is first used, not at boot: resolving it at boot
        // would bind its cache store to the database connection of that moment.
        $this->callAfterResolving(RateLimiter::class, static function (RateLimiter $limiter): void {
            $limiter->for('api-v2-sign-in', static fn(Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
            $limiter->for('api-v2-password-reset', static fn(Request $request): Limit => Limit::perMinute(5)->by((string) $request->ip()));
            $limiter->for('api-v2-download-request', static fn(Request $request): Limit => Limit::perMinute(8)->by((string) $request->ip()));
        });
        Event::subscribe(NodeEnrollmentSubscriber::class);
        Event::listen(DownloadLinkSearchUpdated::class, [RecordDownloadLinkSearchUpdate::class, 'handle']);
        Event::listen(JobProcessing::class, [WorkerBusyStateListener::class, 'processing']);
        Event::listen(JobProcessed::class, [WorkerBusyStateListener::class, 'processed']);
        Event::listen(JobFailed::class, [WorkerBusyStateListener::class, 'processed']);
        // JobAttempted follows every attempt, a retryable exception included, so a retry does not look like an idle worker.
        Event::listen(JobAttempted::class, TrackWorkerJobCompletion::class);
        $this->app->booted(static function (): void {
            Event::listen(Looping::class, [DisconnectIdlePostgresConnections::class, 'afterQueueLoop']);
            Event::listen(ScheduledTaskFinished::class, [DisconnectIdlePostgresConnections::class, 'afterScheduledTask']);
            Event::listen(ScheduledTaskFailed::class, [DisconnectIdlePostgresConnections::class, 'afterScheduledTask']);
            Event::listen(SupervisorLooped::class, [DisconnectIdlePostgresConnections::class, 'afterHorizonLoop']);
            Event::listen(MasterSupervisorLooped::class, [DisconnectIdlePostgresConnections::class, 'afterHorizonLoop']);
            // schedule:work keeps one long-lived process that only spawns schedule:run children;
            // release the boot-time settings PDO so it does not idle for the process lifetime.
            Event::listen(CommandStarting::class, [DisconnectIdlePostgresConnections::class, 'afterScheduleWorkStarted']);
        });
        Event::listen(SourceCircuitOpened::class, SendSourceCircuitAlert::class);

        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            if (in_array($event->route->getName(), ['storage.local', 'storage.local.upload'], true)) {
                $event->route->middleware(['auth', EnsureSuperAdministrator::class]);
            }

            if ($event->route->uri() === 'api/v1/status'
                && ! in_array(GuestSafeStatusResponse::class, $event->route->middleware(), true)) {
                $event->route->middleware(GuestSafeStatusResponse::class);
            }
        });

        $this->app->booted(static function (): void {
            if (app()->runningInConsole() || app()->runningUnitTests()) {
                return;
            }

            try {
                app(UiLoginStateRecorder::class)->record();
            } catch (Throwable $exception) {
                // A crawl event must never prevent the UI from booting when the event store is unavailable.
                report($exception);
            }
        });
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\Search\SearchBudget::class);

        /** @var array{allow_samples: bool, environments: list<string>, settings: list<string>, values: array<string, string|null>, known_defaults: list<string>} $rules */
        $rules = config('insecure_defaults');
        InsecureDefaults::assertSafe($this->app->environment(), $rules, $rules['values']);

        $this->app->singleton(SourceNormalizerRegistry::class, function (Application $app): SourceNormalizerRegistry {
            return new SourceNormalizerRegistry([
                $app->make(JableSourceNormalizer::class),
                $app->make(JavbtcSourceNormalizer::class),
                $app->make(DefaultSourceNormalizer::class),
            ]);
        });

        // BR-2 conflict strategy is swap-able via the interface (REQ-D4).
        $this->app->singleton(ConflictPolicy::class, SourcePriorityConflictPolicy::class);

        // Persistence seams consumed by fetch jobs.
        $this->app->singleton(MovieDraftSink::class, MoviePersister::class);
        $this->app->singleton(PerformerDraftSink::class, PerformerPersister::class);

        $this->app->singleton(TelemetrySanitizer::class);
        $this->app->singleton(OpenObserveClient::class);
        $this->app->singleton(ObservabilityEmitter::class);
        $this->app->singleton(NodeEgressProbe::class);
        $this->app->singleton(WorkerProcessSource::class, ProcWorkerProcessSource::class);

        if ($this->app->environment('testing')) {
            $this->app->singleton(LogStoreInterface::class, ArrayLogStore::class);
        }

        $this->app->singleton(AlertNotifier::class, function (Application $app): AlertNotifier {
            return new CompositeAlertNotifier([
                $app->make(ActivityLogAlertNotifier::class),
                $app->make(TelegramAlertNotifier::class),
            ]);
        });
        $this->app->singleton(AlertDispatcher::class);
        $this->app->singleton(AlertSnapshotReader::class, DatabaseAlertSnapshotReader::class);
        $this->app->singleton(AlertChannelDispatcher::class, static fn(Application $app): AlertChannelDispatcher => new AlertChannelDispatcher([
            'telegram' => $app->make(TelegramAlertChannel::class),
            'webhook' => $app->make(WebhookAlertChannel::class),
        ]));
        $this->app->bind(ReportChannel::class, TelegramAlertNotifier::class);
    }
}

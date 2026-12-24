<?php

declare(strict_types=1);

namespace App\Console\Commands\Crawler;

use App\Repositories\CrawlQueueRepository;
use App\Jobs\FetchDetailJob;
use App\Jobs\FetchGalleryJob;
use App\Jobs\FetchListingJob;
use App\Jobs\FetchPerformerDetailJob;
use App\Jobs\FetchPerformerListingJob;
use App\Models\CrawlQueue;
use App\Models\Source;
use App\Observability\ObservabilityEmitter;
use App\Observability\TraceContext;
use App\Services\Crawl\CrawlQueueService;
use App\Services\Crawl\FeedPoolDiagnostics;
use App\Services\Crawl\FeedPoolStopReason;
use App\Services\Crawl\FeedPoolTurns;
use App\Services\Crawl\FeedRunBudget;
use App\Services\Crawl\FeedSourcePacing;
use App\Services\Crawl\SourceThrottle;
use App\Services\Health\CrawlDispatchHeartbeat;
use App\Support\Crawl\LaravelCrawlQueue;
use Illuminate\Console\Command;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Claims pending crawl_queue rows and dispatches Laravel jobs (buffer → worker pool).
 */
final class FeedPoolCommand extends Command
{
    protected $signature = 'crawler:feed-pool {--limit= : Per-lane jobs for this invocation (defaults to the scaled per-minute setting)} {--scheduled : Apply the current database feed interval}';

    protected $aliases = ['crawl:dispatch'];

    protected $description = 'Claim pending crawl_queue rows and dispatch FetchListing/FetchDetail/Performer/Gallery jobs.';

    public function handle(CrawlQueueService $queue, ObservabilityEmitter $observability, SourceThrottle $throttle, CrawlDispatchHeartbeat $dispatchHeartbeat, FeedPoolDiagnostics $diagnostics): int
    {
        $runStartedAt = hrtime(true);
        $intervalStopReason = null;
        if ($this->option('scheduled') && ! $this->feedIntervalElapsed($intervalStopReason)) {
            $reason = $intervalStopReason ?? FeedPoolStopReason::forQueue(false, true, true, true);
            $this->recordDiagnosticsSafely($diagnostics, [], [], $this->stopReasonsForQueues($this->queues(), (string) $reason), $runStartedAt, 0);
            $this->components->info('Feed interval has not elapsed.');

            return self::SUCCESS;
        }

        // Keep depth reads and Redis pushes in one scope, including concurrent manual feeders.
        $postgres = app(CrawlQueueRepository::class)->driverName() === 'pgsql';
        if ($postgres && ! app(CrawlQueueRepository::class)->tryFeedPoolAdvisoryLock()) {
            $reason = FeedPoolStopReason::forQueue(true, false, true, true);
            $this->recordDiagnosticsSafely($diagnostics, [], [], $this->stopReasonsForQueues($this->queues(), (string) $reason), $runStartedAt, 0);
            $this->components->info('Another feed pool is dispatching.');

            return self::SUCCESS;
        }
        try {
            return $this->feed($queue, $observability, $throttle, $dispatchHeartbeat, $diagnostics, $runStartedAt);
        } finally {
            if ($postgres) {
                app(CrawlQueueRepository::class)->releaseFeedPoolAdvisoryLock();
            }
        }
    }

    private function feed(CrawlQueueService $queue, ObservabilityEmitter $observability, SourceThrottle $throttle, CrawlDispatchHeartbeat $dispatchHeartbeat, FeedPoolDiagnostics $diagnostics, int $runStartedAt): int
    {
        $sourceSnapshots = [];
        /** @var array<string, FeedSourcePacing> $pacing */
        $pacing = [];
        $stopReasons = [];
        $claimRowsExamined = 0;

        try {
            $budget = $this->option('scheduled')
                ? FeedRunBudget::sincePreviousRun($this->feedInterval())
                : FeedRunBudget::forOneInterval($this->feedInterval());
            $limitPerMinute = max(1, (int) config('javmeta_queues.feed_pool_limit', 50));
            $retryLimitPerMinute = max(1, (int) config('javmeta_queues.retry.feed_pool_limit', 5));
            $limitPerRun = $this->runLimit($budget, $limitPerMinute);
            $retryLimitPerRun = $this->runLimit($budget, $retryLimitPerMinute);

            // Keep queued work and recent starts in the same rolling politeness window.
            $horizon = max(1, (int) config('javmeta_queues.pacing_horizon_seconds', 60));
            $activity = $queue->pacingActivityBySource(now()->subSeconds($horizon), 'direct');
            $sourceGaps = $this->sourceGaps($throttle);
            $gapOf = static fn(string $slug): float => $sourceGaps[$slug] ?? 5.0;
            $retryHorizon = max(1, (int) config('javmeta_queues.retry.pacing_horizon_seconds', 60));
            $retryActivity = $queue->pacingActivityBySource(now()->subSeconds($retryHorizon), 'retry');
            $retryMultiplier = max(1.0, (float) config('javmeta_queues.retry.pacing_gap_multiplier', 2.0));
            $pacing = [
                'direct' => new FeedSourcePacing($activity, $horizon, $gapOf),
                'retry' => new FeedSourcePacing($retryActivity, $retryHorizon, static fn(string $slug): float => $gapOf($slug) * $retryMultiplier),
            ];
            foreach (array_unique([...array_keys($sourceGaps), ...array_keys($activity)]) as $slug) {
                $slug = (string) $slug;
                $sourceSnapshots[$slug] = [
                    'budget' => $pacing['direct']->budget($slug),
                    'started' => $activity[$slug]['started'] ?? 0,
                    'waiting' => $activity[$slug]['waiting'] ?? 0,
                ];
            }

            $traceparent = TraceContext::formatTraceparent(TraceContext::newTraceId(), TraceContext::newSpanId());
            $workerId = gethostname() . ':' . getmypid();
            $laneDispatched = ['direct' => 0, 'browser' => 0, 'retry' => 0];
            foreach ($this->queuesByLane() as $lane => $queues) {
                $isRetry = $lane === 'retry';
                // The browser lane has its own rows per run but shares the pacing of a source with the direct lane.
                $lanePacing = $pacing[$isRetry ? 'retry' : 'direct'];
                $laneDispatched[$lane] = $this->feedLane(
                    $lane,
                    $queues,
                    $isRetry ? $retryLimitPerRun : $limitPerRun,
                    function (string $kind) use ($queue, $observability, $lane, $queues, $lanePacing, $traceparent, $workerId, &$claimRowsExamined): ?string {
                        return $this->dispatchNext($queue, $observability, $queues[$kind], $kind, $lane, $lanePacing, $traceparent, $workerId, $claimRowsExamined);
                    },
                    $observability,
                    $stopReasons,
                );
            }
            $dispatched = array_sum($laneDispatched);

            $this->emitDispatchMetrics($laneDispatched, $limitPerMinute, $limitPerRun, $retryLimitPerRun, $observability);

            $observability->emitOps('crawl_dispatch', ['dispatched' => $dispatched]);
            if ($dispatched > 0) {
                $dispatchHeartbeat->record();
            }
            $this->components->info("Dispatched {$dispatched} crawl job(s).");

            return self::SUCCESS;
        } finally {
            $this->recordDiagnosticsSafely($diagnostics, $sourceSnapshots, $this->dispatchedBySource($pacing), $stopReasons, $runStartedAt, $claimRowsExamined);
        }
    }

    /**
     * @param array<string, FeedSourcePacing> $pacing
     * @return array<string, int>
     */
    private function dispatchedBySource(array $pacing): array
    {
        $dispatched = [];
        foreach ($pacing as $lanePacing) {
            foreach ($lanePacing->dispatchedBySource() as $source => $count) {
                $dispatched[$source] = ($dispatched[$source] ?? 0) + $count;
            }
        }

        return $dispatched;
    }

    /** @param array{direct: int, browser: int, retry: int} $laneDispatched */
    private function emitDispatchMetrics(array $laneDispatched, int $limitPerMinute, int $limitPerRun, int $retryLimitPerRun, ObservabilityEmitter $observability): void
    {
        foreach ($laneDispatched as $lane => $count) {
            $laneLimitPerMinute = $lane === 'retry' ? max(1, (int) config('javmeta_queues.retry.feed_pool_limit', 5)) : $limitPerMinute;
            $laneLimitPerRun = $lane === 'retry' ? $retryLimitPerRun : $limitPerRun;
            $observability->emitOps('feed_dispatched', [
                'lane' => $lane,
                'dispatched' => $count,
                'limit_per_minute' => $laneLimitPerMinute,
                'limit_per_run' => $laneLimitPerRun,
            ]);
            if ($laneLimitPerRun === 0 || $count >= $laneLimitPerRun) {
                $observability->emitOps('feed_gated', [
                    'reason' => 'global_cap',
                    'lane' => $lane,
                    'limit_per_minute' => $laneLimitPerMinute,
                    'limit_per_run' => $laneLimitPerRun,
                ]);
            }
        }
    }

    /**
     * @param array<string, string> $queues kind => queue name
     * @param callable(string): ?string $dispatchNext
     * @param list<array{queue: string, lane: string, reason: string}> $stopReasons
     */
    private function feedLane(string $lane, array $queues, int $limitPerRun, callable $dispatchNext, ObservabilityEmitter $observability, array &$stopReasons): int
    {
        $capacities = array_fill_keys(array_keys($queues), 0);
        $earlierRuns = 0;
        if ($limitPerRun > 0) {
            // Without rows to give, the depth of the queues does not matter and nobody loses a turn.
            $capacities = array_map(fn(string $queueName): int => $this->capacity($queueName, $observability), $queues);
            $runsKey = 'javmeta:crawl:feed-pool:runs:' . $lane;
            $earlierRuns = (int) Cache::get($runsKey, 0);
            Cache::forever($runsKey, $earlierRuns + 1);
        }

        $turns = FeedPoolTurns::share($limitPerRun, $earlierRuns, $capacities, $dispatchNext);
        foreach ($turns['stop_reasons'] as $kind => $reason) {
            $stopReasons[] = ['queue' => $queues[$kind], 'lane' => $lane, 'reason' => $reason];
        }

        return $turns['dispatched'];
    }

    /** @return array<string, float> */
    private function sourceGaps(SourceThrottle $throttle): array
    {
        $sourceGaps = [];
        foreach (app(CrawlQueueRepository::class)->modelQuery(Source::class)->get() as $source) {
            $gap = $throttle->currentGap($source);
            $sourceGaps[(string) $source->slug] = $throttle->isOverridden($source) ? $gap : max(1.0, $gap);
        }

        return $sourceGaps;
    }

    /** Claims and dispatches one row of the queue; returns the stop reason when there is none to claim. */
    private function dispatchNext(CrawlQueueService $queue, ObservabilityEmitter $observability, string $queueName, string $kind, string $lane, FeedSourcePacing $pacing, string $traceparent, string $workerId, int &$claimRowsExamined): ?string
    {
        $excludedSources = $pacing->exhaustedSources();
        /** @var array{rows_examined: int, stop_reason: ?string} $claimDiagnostics */
        $claimDiagnostics = [];
        $row = $queue->claimNext($workerId, $kind, $excludedSources, $lane, $claimDiagnostics);
        $claimRowsExamined += $claimDiagnostics['rows_examined'];
        if (! $row instanceof CrawlQueue) {
            if ($excludedSources !== []) {
                $observability->emitOps('feed_gated', [
                    'reason' => 'source_budget',
                    'lane' => $lane,
                    'queue' => $queueName,
                    'sources' => count($excludedSources),
                ]);
            }

            return (string) ($claimDiagnostics['stop_reason'] ?? 'no_due_rows');
        }

        $delay = $pacing->reserve((string) $row->source_slug);
        $pending = $this->dispatchJob($row, $queueName, $traceparent, $workerId);
        // A zero delay would still park the job in the delayed set; only pace the rows that really wait.
        if ($delay > 0) {
            $pending?->delay($delay);
        }

        return null;
    }

    /** @param array<string, string> $queues
     *  @return list<array{queue: string, lane: string, reason: string}>
     */
    private function stopReasonsForQueues(array $queues, string $reason): array
    {
        $stops = [];
        foreach ($queues as $key => $queueName) {
            $stops[] = [
                'queue' => $queueName,
                'lane' => $this->laneAndKind($key)[0],
                'reason' => $reason,
            ];
        }

        return $stops;
    }

    /**
     * @param array<string, array{budget: int, started: int, waiting: int}> $sources
     * @param array<string, int> $dispatchedBySource
     * @param list<array{queue: string, lane: string, reason: string}> $stopReasons
     */
    private function recordDiagnosticsSafely(FeedPoolDiagnostics $diagnostics, array $sources, array $dispatchedBySource, array $stopReasons, int $runStartedAt, int $claimRowsExamined): void
    {
        try {
            $diagnostics->recordRun(
                $sources,
                $dispatchedBySource,
                $stopReasons,
                (int) ((hrtime(true) - $runStartedAt) / 1_000_000),
                $claimRowsExamined,
            );
        } catch (Throwable) {
            // Diagnostics must not delay or interrupt feed dispatch.
        }
    }

    private function capacity(string $queueName, ObservabilityEmitter $observability): int
    {
        $depthLimit = LaravelCrawlQueue::depthLimit($queueName);
        $depth = LaravelCrawlQueue::readyDepth($queueName);
        $capacity = max(0, $depthLimit - $depth);
        if ($depth >= $depthLimit) {
            $observability->emitOps('pool_gated', ['queue' => $queueName, 'depth' => $depth, 'threshold' => $depthLimit]);
        }
        if ($depth > 0) {
            $observability->emitOps('feed_gated', [
                'reason' => 'depth',
                'lane' => in_array($queueName, (array) config('javmeta_queues.browser_names', []), true)
                    ? 'browser'
                    : (in_array($queueName, (array) config('javmeta_queues.retry_names', []), true) ? 'retry' : 'direct'),
                'queue' => $queueName,
                'depth' => $depth,
                'threshold' => $depthLimit,
            ]);
        }

        return $capacity;
    }

    private function runLimit(FeedRunBudget $budget, int $limitPerMinute): int
    {
        $rows = $budget->rows($limitPerMinute);

        return $this->option('limit') === null ? $rows : min($rows, max(1, (int) $this->option('limit')));
    }

    private function feedInterval(): int
    {
        $interval = (int) config('javmeta_queues.feed_interval_seconds', 10);

        return in_array($interval, [5, 10, 15, 30, 60], true) ? $interval : 10;
    }

    private function feedIntervalElapsed(?string &$stopReason = null): bool
    {
        $interval = $this->feedInterval();
        $lock = Cache::lock('javmeta:crawl:feed-pool:interval-lock', 5);
        if (! $lock->get()) {
            $stopReason = 'advisory_lock';

            return false;
        }

        try {
            $last = (int) Cache::get('javmeta:crawl:feed-pool:last-scheduled', 0);
            if ($last > 0 && now()->timestamp < $last + $interval) {
                $stopReason = 'interval_not_elapsed';

                return false;
            }
            Cache::put('javmeta:crawl:feed-pool:last-scheduled', now()->timestamp, 86400);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function dispatchJob(CrawlQueue $row, string $queueName, string $traceparent, string $workerId): ?PendingDispatch
    {
        $pending = match ($row->kind) {
            CrawlQueue::KIND_LISTING => FetchListingJob::dispatch($row->id, $traceparent, $workerId),
            CrawlQueue::KIND_DETAIL => FetchDetailJob::dispatch($row->id, $traceparent, $workerId),
            CrawlQueue::KIND_PERFORMER_LISTING => FetchPerformerListingJob::dispatch($row->id, $traceparent, $workerId),
            CrawlQueue::KIND_PERFORMER_DETAIL => FetchPerformerDetailJob::dispatch($row->id, $traceparent, $workerId),
            CrawlQueue::KIND_GALLERY => FetchGalleryJob::dispatch($row->id, $traceparent, $workerId),
            default => null,
        };

        return $pending?->onQueue($queueName);
    }

    /** @return array<'direct'|'browser'|'retry', array<string, string>> lane => kind => queue name */
    private function queuesByLane(): array
    {
        $lanes = [];
        foreach (array_filter($this->queues(), static fn(string $name): bool => $name !== '') as $key => $queueName) {
            [$lane, $kind] = $this->laneAndKind($key);
            $lanes[$lane][$kind] = $queueName;
        }

        return $lanes;
    }

    /** @return array{'direct'|'browser'|'retry', string} */
    private function laneAndKind(string $key): array
    {
        foreach (['browser', 'retry'] as $lane) {
            if (str_starts_with($key, $lane . ':')) {
                return [$lane, substr($key, strlen($lane) + 1)];
            }
        }

        return ['direct', $key];
    }

    /** @return array<string, string> */
    private function queues(): array
    {
        /** @var array<string, string> $crawlQueueNames */
        $crawlQueueNames = config('javmeta_queues.names', []);
        /** @var list<string> $feedPoolNames */
        $feedPoolNames = config('javmeta_queues.feed_pool_names', array_values($crawlQueueNames));
        $queues = [];
        foreach ($feedPoolNames as $queueName) {
            $kind = array_search($queueName, $crawlQueueNames, true);
            if (is_string($kind)) {
                $queues[$kind] = $queueName;
            }
        }
        /** @var array<string, string> $browserNames */
        $browserNames = config('javmeta_queues.browser_names', []);
        if (config('javmeta_queues.lanes_enabled', true)) {
            foreach ($browserNames as $kind => $name) {
                if (in_array($name, $feedPoolNames, true)) {
                    $queues['browser:' . $kind] = $name;
                }
            }
        }
        /** @var array<string, string> $retryNames */
        $retryNames = config('javmeta_queues.retry_names', []);
        foreach ($retryNames as $kind => $name) {
            if (in_array($name, $feedPoolNames, true)) {
                $queues['retry:' . $kind] = $name;
            }
        }

        return $queues;
    }
}

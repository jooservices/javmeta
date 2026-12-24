<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Repositories\AlertOperationsServiceRepository;
use App\Services\Notifications\NotificationRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/** @phpstan-import-type AlertSnapshot from AlertSnapshotReader */
final class AlertEvaluationService
{
    private const LAST_EVALUATED_KEY = 'javmeta:alerts:last-evaluated-at';

    public function __construct(
        private readonly AlertSnapshotReader $snapshotReader,
        private readonly AlertRuleEvaluator $rules,
        private readonly AlertMessageFormatter $messages,
        private readonly AlertDispatcher $dispatcher,
        private readonly NotificationRenderer $notifications,
        private readonly AlertTemplateValues $templateValues,
        private readonly AlertOperationsServiceRepository $repository,
    ) {}

    public function evaluate(): bool
    {
        if (! (bool) config('javmeta_alerts.enabled', true)) {
            return false;
        }

        $lock = Cache::lock('javmeta:alerts:evaluation', $this->lockLeaseSeconds());
        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->evaluateLocked();
        } finally {
            $lock->release();
        }
    }

    private function evaluateLocked(): bool
    {
        if (! $this->intervalElapsed()) {
            return false;
        }

        $window = max(1, (int) config('javmeta_alerts.window_minutes', 15));
        $snapshot = $this->snapshotReader->snapshot(CarbonImmutable::now()->subMinutes($window));
        $firing = $this->rules->evaluate($snapshot);
        $active = $this->repository->activeEvents();

        foreach ($firing as $rule => $condition) {
            $event = $active[$rule] ?? null;
            if (! is_array($event)) {
                $this->supersedePendingRecoveries($rule);
                $event = $this->repository->createEvent([
                    'rule' => $rule,
                    'severity' => $condition['severity'],
                    'value' => $condition['value'],
                    'threshold' => $condition['threshold'],
                    'started_at' => now(),
                    'last_sampled_at' => now(),
                ]);
            } else {
                $attributes = [
                    'severity' => $condition['severity'],
                    'value' => $condition['value'],
                    'threshold' => $condition['threshold'],
                    'last_sampled_at' => now(),
                ];
                $this->persistEvent($event, $attributes);
            }

            if (! str_starts_with($rule, 'source_success_rate:') || ! array_key_exists('success_rate', $firing)) {
                $this->notifyIfDue($event, $rule, $condition);
            }
            unset($active[$rule]);
        }

        foreach ($active as $rule => $event) {
            $this->resolve($event, (string) $rule, $snapshot);
        }

        $this->retryPendingRecoveries();
        $this->pruneHistory();
        Cache::put(self::LAST_EVALUATED_KEY, now()->getTimestamp(), now()->addDay());

        return true;
    }

    /** @param array{severity: string, value: float|int, threshold: float|int, context: array<string, mixed>} $condition */
    private function notifyIfDue(array &$event, string $rule, array $condition): void
    {
        $channelState = $this->channelState($event);
        $now = now()->getTimestamp();
        $cooldown = $this->cooldownSeconds();
        $dueChannels = [];

        foreach ($this->dispatcher->enabledChannels() as $channel) {
            $lastAttempt = $channelState[$channel]['open_attempted_at'] ?? null;
            if (is_numeric($lastAttempt) && $now - (int) $lastAttempt < $cooldown) {
                continue;
            }

            $channelState[$channel]['open_attempted_at'] = $now;
            $dueChannels[] = $channel;
        }

        if ($dueChannels === []) {
            return;
        }

        $this->persistEvent($event, ['channel_state' => $channelState]);
        $message = $this->notificationMessage($rule, $condition, initialWarning: $this->hasPendingEntityChannels($rule, $channelState, $dueChannels));
        $delivered = $this->dispatcher->dispatchChannels(
            $message['subject'],
            $message['body'],
            $message['context'],
            onlyChannels: $this->channelsForPendingEntityDelivery($rule, $channelState, $dueChannels),
        );
        if ($delivered !== []) {
            foreach ($delivered as $channel) {
                $channelState[$channel]['open_notified_at'] = now()->getTimestamp();
            }
            $this->persistEvent($event, ['channel_state' => $channelState, 'notified_at' => now()]);
        }
    }

    /** @param AlertSnapshot $snapshot */
    private function resolve(array &$event, string $rule, array $snapshot): void
    {
        $measurement = $this->rules->measurement($rule, $snapshot);
        if ($measurement === null && $this->needsRateSample($rule, $snapshot)) {
            $this->closeIfStale($event);

            return;
        }
        $value = $measurement['value'] ?? (float) $event['value'];
        $threshold = $measurement['threshold'] ?? (float) $event['threshold'];
        $severity = (string) $event['severity'];
        $context = $measurement['context'] ?? [];
        $condition = [
            'severity' => $severity,
            'value' => $value,
            'threshold' => $threshold,
            'context' => $context,
        ];

        $attributes = [
            'value' => $value,
            'threshold' => $threshold,
            'last_sampled_at' => now(),
            'resolved_at' => now(),
        ];
        if (! (bool) config('javmeta_alerts.recovery_notice', true)) {
            $attributes['recovery_completed_at'] = now();
        }
        $this->persistEvent($event, $attributes);
        if ((bool) config('javmeta_alerts.recovery_notice', true)) {
            $this->attemptRecovery($event, $rule, $condition);
        }
        $templateKey = $this->messages->templateKey($rule);
        if ($templateKey !== null && $event['recovery_completed_at'] !== null) {
            app(\App\Services\Notifications\NotificationPolicyDispatcher::class)->resolveCause($templateKey, $rule);
        }
    }

    /**
     * A rate alert that has had no sample for a whole day describes a state nobody can measure or act on any more, so it
     * closes quietly instead of staying open (and counted as active) forever.
     *
     * @param array<string, mixed> $event
     */
    private function closeIfStale(array &$event): void
    {
        $lastSampledAt = $event['last_sampled_at'] ?? $event['started_at'] ?? null;
        if ($lastSampledAt === null) {
            return;
        }

        $staleAfter = now()->subHours(max(1, (int) config('javmeta_alerts.stale_event_hours', 24)));
        if (CarbonImmutable::parse($lastSampledAt)->greaterThan($staleAfter)) {
            return;
        }

        $this->persistEvent($event, ['resolved_at' => now(), 'recovery_completed_at' => now()]);
    }

    /** @param array{severity: string, value: float|int, threshold: float|int, context: array<string, mixed>} $condition */
    private function attemptRecovery(array &$event, string $rule, array $condition): void
    {
        $channelState = $this->channelState($event);
        $openChannels = array_values(array_filter(
            array_keys($channelState),
            static fn(string $channel): bool => is_numeric($channelState[$channel]['open_notified_at'] ?? null),
        ));

        if ($openChannels === []) {
            $this->persistEvent($event, ['recovery_completed_at' => now()]);

            return;
        }

        $maxAttempts = max(1, (int) config('javmeta_alerts.recovery_retry_max_attempts', 3));
        $cooldown = $this->cooldownSeconds();
        $now = now()->getTimestamp();
        $dueChannels = [];
        foreach ($openChannels as $channel) {
            $channelAttempts = (int) ($channelState[$channel]['recovery_attempts'] ?? 0);
            $lastAttempt = $channelState[$channel]['recovery_attempted_at'] ?? null;
            if (is_numeric($channelState[$channel]['recovery_notified_at'] ?? null)
                || $channelAttempts >= $maxAttempts
                || (is_numeric($lastAttempt) && $now - (int) $lastAttempt < $cooldown)) {
                continue;
            }

            $channelState[$channel]['recovery_attempts'] = $channelAttempts + 1;
            $channelState[$channel]['recovery_attempted_at'] = $now;
            $dueChannels[] = $channel;
        }

        if ($dueChannels !== []) {
            $this->persistEvent($event, ['channel_state' => $channelState]);
            $condition['severity'] = 'info';
            $message = $this->notificationMessage($rule, $condition, true);
            $delivered = $this->dispatcher->dispatchChannels(
                $message['subject'],
                $message['body'],
                $message['context'],
                onlyChannels: $dueChannels,
                recoveryManaged: true,
            );
            foreach ($delivered as $channel) {
                $channelState[$channel]['recovery_notified_at'] = now()->getTimestamp();
            }
        }

        $complete = true;
        foreach ($openChannels as $channel) {
            if (is_numeric($channelState[$channel]['recovery_notified_at'] ?? null)) {
                continue;
            }

            if ((int) ($channelState[$channel]['recovery_attempts'] ?? 0) >= $maxAttempts) {
                $channelState[$channel]['recovery_failed_at'] ??= now()->getTimestamp();

                continue;
            }

            $complete = false;
        }
        $attributes = ['channel_state' => $channelState];
        if ($complete) {
            $attributes['recovery_completed_at'] = now();
        }
        $this->persistEvent($event, $attributes);
    }

    /**
     * A rule that fires again ends the unfinished recovery of its previous episode before the new episode is opened,
     * so the policy cause of the old episode is finalized and the new one starts its own escalation interval.
     */
    private function supersedePendingRecoveries(string $rule): void
    {
        $templateKey = $this->messages->templateKey($rule);
        foreach ($this->repository->pendingRecoveries() as $pending) {
            if ((string) $pending['rule'] !== $rule) {
                continue;
            }

            $this->persistEvent($pending, ['recovery_completed_at' => now()]);
            if ($templateKey !== null) {
                app(\App\Services\Notifications\NotificationPolicyDispatcher::class)->resolveCause($templateKey, $rule);
            }
        }
    }

    private function retryPendingRecoveries(): void
    {
        $openRules = array_fill_keys($this->repository->activeRules(), true);

        foreach ($this->repository->pendingRecoveries() as $event) {
            $rule = (string) $event['rule'];
            if (isset($openRules[$rule])) {
                $this->persistEvent($event, ['recovery_completed_at' => now()]);

                continue;
            }

            $condition = [
                'severity' => 'info',
                'value' => (float) $event['value'],
                'threshold' => (float) $event['threshold'],
                'context' => [],
            ];
            $this->attemptRecovery($event, $rule, $condition);
            $templateKey = $this->messages->templateKey($rule);
            if ($templateKey !== null && $event['recovery_completed_at'] !== null) {
                app(\App\Services\Notifications\NotificationPolicyDispatcher::class)->resolveCause($templateKey, $rule);
            }
        }
    }

    /** @param AlertSnapshot $snapshot */
    private function needsRateSample(string $rule, array $snapshot): bool
    {
        if (in_array($rule, ['success_rate', 'success_rate_critical', 'blocked_ratio'], true)) {
            return true;
        }
        foreach (['source_success_rate:', 'backlog_growth:', 'success_rate:', 'blocked_ratio:'] as $prefix) {
            if (str_starts_with($rule, $prefix)) {
                return str_starts_with($prefix, 'success_rate:') || str_starts_with($prefix, 'blocked_ratio:') ? (bool) config('javmeta_alerts.entity_rules_enabled', true) : in_array(substr($rule, strlen($prefix)), $snapshot['enabled_sources'], true);
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, array<string, int>>
     */
    private function channelState(array $event): array
    {
        $state = $event['channel_state'] ?? null;

        return is_array($state) ? $state : [];
    }

    private function cooldownSeconds(): int
    {
        return max(1, (int) config('javmeta_alerts.cooldown_minutes', 30)) * 60;
    }

    private function lockLeaseSeconds(): int
    {
        $sources = $this->repository->enabledSourceCount();
        $pendingRecoveries = $this->repository->pendingRecoveryCount();
        $channelCount = max(1, count($this->dispatcher->enabledChannels()));
        $timeout = max(
            1,
            (int) config('javmeta_alerts.webhook_timeout_seconds', 5),
            (int) config('javmeta_alerts.telegram.timeout', 5),
        );
        $possibleDispatches = $sources * 2 + 4 + $pendingRecoveries;

        return max(60, $possibleDispatches * $channelCount * $timeout + 60);
    }

    /** @param array{severity: string, value: float|int, threshold: float|int, context: array<string, mixed>} $condition
     *  @return array{subject: string, body: string, context: array<string, mixed>}
     */
    private function notificationMessage(string $rule, array $condition, bool $resolved = false, bool $initialWarning = false): array
    {
        $context = $condition['context'] + [
            'alert_state' => $resolved ? 'resolved' : 'open',
            'severity' => $resolved ? 'info' : $condition['severity'],
            'rule' => $rule,
            'value' => $condition['value'],
            'threshold' => $condition['threshold'],
        ];
        if ($this->isEntityRule($rule)) {
            $context['notification_entity_alert'] = true;
            if (! $resolved && $initialWarning) {
                $context['notification_initial_warning'] = true;
            }
        }
        $key = $this->messages->templateKey($rule);
        if ($key === null) {
            return ['subject' => '', 'body' => '', 'context' => $context];
        }

        $values = $context;
        unset($values['severity']);
        $templateValues = $this->templateValues->for($rule, $condition, $resolved);
        $values += $templateValues;
        $rendered = $this->notifications->render($key, $values);
        $context['severity'] = $resolved ? 'info' : $rendered['severity'];
        $context += $templateValues;
        $context['template_key'] = $key;
        $context['template_rendered'] = true;

        return ['subject' => $rendered['title'], 'body' => $rendered['body'], 'context' => $context];
    }

    private function intervalElapsed(): bool
    {
        $lastEvaluated = Cache::get(self::LAST_EVALUATED_KEY);
        if (! is_numeric($lastEvaluated)) {
            return true;
        }

        $interval = max(60, (int) config('javmeta_alerts.evaluate_interval_seconds', 60));

        return now()->getTimestamp() - (int) $lastEvaluated >= $interval;
    }

    private function pruneHistory(): void
    {
        $retentionDays = max(1, (int) config('javmeta_alerts.history_retention_days', 90));
        $this->repository->pruneResolvedBefore(now()->subDays($retentionDays));
    }

    /** @param array<string, mixed> $event
     *  @param array<string, mixed> $attributes
     */
    private function persistEvent(array &$event, array $attributes): void
    {
        $event = array_replace($event, $attributes);
        $this->repository->updateEvent((int) $event['id'], $attributes);
    }

    private function isEntityRule(string $rule): bool
    {
        return in_array($rule, ['success_rate:movies', 'success_rate:performers', 'blocked_ratio:movies', 'blocked_ratio:performers'], true);
    }

    /** @param array<string, array<string, int>> $channelState
     *  @param list<string> $dueChannels
     *  @return list<string>
     */
    private function pendingEntityChannels(string $rule, array $channelState, array $dueChannels): array
    {
        if (! $this->isEntityRule($rule)) {
            return [];
        }

        return array_values(array_filter(
            $dueChannels,
            static fn(string $channel): bool => ! is_numeric($channelState[$channel]['open_notified_at'] ?? null),
        ));
    }

    /** @param array<string, array<string, int>> $channelState
     *  @param list<string> $dueChannels
     */
    private function hasPendingEntityChannels(string $rule, array $channelState, array $dueChannels): bool
    {
        return $this->pendingEntityChannels($rule, $channelState, $dueChannels) !== [];
    }

    /** @param array<string, array<string, int>> $channelState
     *  @param list<string> $dueChannels
     *  @return list<string>
     */
    private function channelsForPendingEntityDelivery(string $rule, array $channelState, array $dueChannels): array
    {
        $pendingChannels = $this->pendingEntityChannels($rule, $channelState, $dueChannels);

        return $pendingChannels !== [] ? $pendingChannels : $dueChannels;
    }
}

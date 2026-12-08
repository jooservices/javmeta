<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Observability\MetricStreams;
use App\Repositories\AlertOperationsServiceRepository;
use App\Repositories\AlertSnapshotServiceRepository;
use Carbon\CarbonImmutable;

final class AlertMetrics
{
    public function __construct(
        private readonly AlertOperationsServiceRepository $repository,
        private readonly AlertSnapshotServiceRepository $snapshotRepository,
    ) {}

    /** @return list<array{name: string, value: int|float, labels?: array<string, string>}> */
    public function points(): array
    {
        $activeRules = $this->repository->activeRules();
        $knownRules = ['success_rate', 'blocked_ratio', 'postgres_connections', 'dispatch_age'];
        foreach ($this->repository->enabledSourceSlugs() as $source) {
            $knownRules[] = 'source_success_rate:' . $source;
            $knownRules[] = 'backlog_age:' . $source;
            $knownRules[] = 'backlog_growth:' . $source;
        }
        $rules = array_values(array_unique(array_merge($knownRules, $activeRules)));
        $points = [];

        foreach ($rules as $rule) {
            $points[] = [
                'name' => MetricStreams::NAMES['alert_firing'],
                'value' => in_array($rule, $activeRules, true) ? 1 : 0,
                'labels' => ['rule' => $rule],
            ];
        }

        return array_merge($points, $this->entityRatioPoints(), $this->eventCountPoints());
    }

    /** @return list<array{name: string, value: float, labels: array{entity: string}}> */
    private function entityRatioPoints(): array
    {
        $now = CarbonImmutable::now();
        $attempts = $this->snapshotRepository->attemptsByEntity(
            $now->subMinutes(max(1, (int) config('javmeta_alerts.window_minutes', 15))),
            $now,
        );
        $points = [];
        foreach (['movies', 'performers'] as $entity) {
            $stats = $attempts[$entity] ?? ['attempts' => 0, 'successes' => 0, 'blocked' => 0];
            $points[] = [
                'name' => MetricStreams::NAMES['entity_success_ratio'],
                'value' => (float) ($stats['successes'] * 100 / max(1, $stats['attempts'])),
                'labels' => ['entity' => $entity],
            ];
            $points[] = [
                'name' => MetricStreams::NAMES['entity_blocked_ratio'],
                'value' => (float) ($stats['blocked'] * 100 / max(1, $stats['attempts'])),
                'labels' => ['entity' => $entity],
            ];
        }

        return $points;
    }

    /** @return list<array{name: string, value: int, labels: array{state: string, severity: string}}> */
    private function eventCountPoints(): array
    {
        $retentionDays = max(1, (int) config('javmeta_alerts.history_retention_days', 90));
        $counts = $this->repository->recentEventCounts(now()->subDays($retentionDays));

        $points = [];
        foreach (['firing', 'resolved'] as $state) {
            foreach (['warning', 'critical', 'info'] as $severity) {
                $points[] = [
                    'name' => MetricStreams::NAMES['alert_event_count'],
                    'value' => $counts[$state . ':' . $severity] ?? 0,
                    'labels' => ['state' => $state, 'severity' => $severity],
                ];
            }
        }

        return $points;
    }
}

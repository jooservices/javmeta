<?php

declare(strict_types=1);

namespace App\Services\Alerts;

/** Maps evaluator rules to their database-backed notification template keys. */
final class AlertMessageFormatter
{
    public function templateKey(string $rule): ?string
    {
        if (str_starts_with($rule, 'success_rate:')) {
            return 'crawl.success_rate_low.' . substr($rule, strlen('success_rate:'));
        }
        if (str_starts_with($rule, 'blocked_ratio:')) {
            return 'crawl.blocked_ratio_high.' . substr($rule, strlen('blocked_ratio:'));
        }
        if (str_starts_with($rule, 'source_success_rate:')) {
            return 'crawl.source_success_low';
        }
        if (str_starts_with($rule, 'backlog_age:')) {
            return 'crawl.backlog_age_high';
        }
        if (str_starts_with($rule, 'backlog_growth:')) {
            return 'crawl.backlog_growth_high';
        }

        return match ($rule) {
            'success_rate' => 'crawl.success_rate_low',
            'success_rate_critical' => 'crawl.success_rate_critical',
            'blocked_ratio' => 'crawl.blocked_ratio_high',
            'postgres_connections' => 'database.connections_high',
            'dispatch_age' => 'crawl.dispatch_delayed',
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Alerts;

use App\Contracts\AlertNotifier;
use App\Services\Alerts\AlertChannel;
use App\Services\Alerts\AlertChannelDispatcher;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Notifications\NotificationPolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class SourceAlertPartialDeliveryBehaviorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-02 10:00:00 UTC');
        Cache::flush();
        config(['javmeta_alerts.channels' => ['telegram', 'webhook']]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_source_warning_retries_the_failed_channel_after_escalation_and_cooldowns(): void
    {
        $attempts = ['telegram' => 0, 'webhook' => 0];
        $webhook = new class ($attempts) implements AlertChannel {
            /** @param array<string, int> $attempts */
            public function __construct(private array &$attempts) {}

            public function send(string $subject, string $body, array $context = []): bool
            {
                $this->attempts['webhook']++;

                return $this->attempts['webhook'] > 1;
            }
        };
        $telegram = new class ($attempts) implements AlertChannel {
            /** @param array<string, int> $attempts */
            public function __construct(private array &$attempts) {}

            public function send(string $subject, string $body, array $context = []): bool
            {
                $this->attempts['telegram']++;

                return true;
            }
        };
        $dispatcher = $this->dispatcher(['telegram' => $telegram, 'webhook' => $webhook]);
        $context = $this->sourceContext();
        $this->savePolicy(['cooldown_minutes' => 1, 'escalation_minutes' => 1]);

        self::assertSame([], $dispatcher->dispatchChannels('', '', $context));
        self::assertSame(['telegram' => 0, 'webhook' => 0], $attempts);

        CarbonImmutable::setTestNow(now()->addMinutes(2));
        self::assertSame(['telegram'], $dispatcher->dispatchChannels('', '', $context));

        CarbonImmutable::setTestNow(now()->addMinutes(1));
        self::assertSame(['telegram', 'webhook'], $dispatcher->dispatchChannels('', '', $context));
        self::assertSame(['telegram' => 2, 'webhook' => 2], $attempts);
    }

    public function test_source_recovery_retry_is_blocked_after_partial_delivery_by_shared_policy_path(): void
    {
        $webhook = new class implements AlertChannel {
            public function send(string $subject, string $body, array $context = []): bool
            {
                return ($context['alert_state'] ?? null) !== 'resolved';
            }
        };
        $telegram = new class implements AlertChannel {
            public function send(string $subject, string $body, array $context = []): bool
            {
                return true;
            }
        };
        $dispatcher = $this->dispatcher(['telegram' => $telegram, 'webhook' => $webhook]);
        $context = $this->sourceContext();
        $this->savePolicy(['tier' => 'critical', 'cooldown_minutes' => 1]);

        self::assertSame(['telegram', 'webhook'], $dispatcher->dispatchChannels('', '', $context));
        self::assertSame(
            ['telegram'],
            $dispatcher->dispatchChannels('', '', array_replace($context, ['alert_state' => 'resolved', 'severity' => 'info'])),
        );

        CarbonImmutable::setTestNow(now()->addMinutes(2));
        self::assertSame(
            [],
            $dispatcher->dispatchChannels('', '', array_replace($context, ['alert_state' => 'resolved', 'severity' => 'info']), onlyChannels: ['webhook']),
        );
    }

    /** @param array<string, AlertChannel> $channels */
    private function dispatcher(array $channels): AlertDispatcher
    {
        return new AlertDispatcher(app(AlertNotifier::class), new AlertChannelDispatcher($channels));
    }

    /** @return array<string, mixed> */
    private function sourceContext(): array
    {
        return [
            'template_key' => 'crawl.source_success_low',
            'rule' => 'source_success_rate:javbus',
            'notification_cause' => 'source_success_rate:javbus',
            'source_slug' => 'javbus',
            'success_rate' => 61,
            'minimum_rate' => 75,
            'attempts' => 100,
            'window_minutes' => 15,
            'alert_state' => 'open',
            'severity' => 'warning',
        ];
    }

    /** @param array<string, mixed> $changes */
    private function savePolicy(array $changes): void
    {
        $service = app(NotificationPolicyService::class);
        $policy = $service->get('crawl.source_success_low');
        self::assertNotNull($policy);
        $service->save('crawl.source_success_low', [...$policy, ...$changes], null);
    }
}

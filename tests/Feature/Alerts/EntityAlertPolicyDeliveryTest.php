<?php

declare(strict_types=1);

namespace Tests\Feature\Alerts;

use App\Notifications\TelegramAlertNotifier;
use App\Services\Alerts\AlertChannelDispatcher;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\TelegramAlertChannel;
use App\Services\Alerts\WebhookAlertChannel;
use App\Services\Notifications\NotificationPolicyService;
use App\Services\Settings\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use JOOservices\LaravelConfig\Contracts\ConfigStore;
use JOOservices\LaravelConfig\Testing\FakeConfigStore;
use JOOservices\Client\Client\ClientBuilder;
use JOOservices\Client\Testing\TestResponse;
use JOOservices\Client\Testing\TestResponseSequence;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EntityAlertPolicyDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ConfigStore::class, new FakeConfigStore());
        $this->app->forgetInstance(SettingsService::class);
        Cache::flush();
        config([
            'javmeta_alerts.enabled' => true,
            'javmeta_alerts.channels' => ['telegram', 'webhook'],
            'javmeta_alerts.telegram.bot_token' => 'test-token',
            'javmeta_alerts.telegram.chat_id' => '12345',
            'javmeta_alerts.telegram.api_base' => 'https://api.telegram.org',
            'laravel-notifications.channels.telegram.bot_token' => 'test-token',
            'laravel-notifications.channels.telegram.chat_id' => '12345',
            'laravel-notifications.channels.telegram.api_base' => 'https://api.telegram.org',
            'javmeta_alerts.webhook_url' => 'https://hooks.example.test/alerts',
            'javmeta_alerts.webhook_timeout_seconds' => 5,
        ]);
        ClientBuilder::fake()->respond(
            'POST',
            '*',
            (new TestResponseSequence())
                ->push(TestResponse::json(['ok' => true]))
                ->push(TestResponse::json(['ok' => true])),
        );
        Http::fake(['hooks.example.test/*' => Http::response([], 200)]);
    }

    protected function tearDown(): void
    {
        ClientBuilder::clearFake();
        parent::tearDown();
    }

    public function test_warning_recovery_reaches_real_telegram_and_webhook_channels(): void
    {
        $context = $this->entityContext();
        $dispatcher = $this->dispatcher();

        self::assertSame(['telegram', 'webhook'], $dispatcher->dispatchChannels('', '', $context));
        self::assertSame(
            ['telegram', 'webhook'],
            $dispatcher->dispatchChannels('', '', array_replace($context, ['alert_state' => 'resolved', 'severity' => 'info'])),
        );

        $telegramRequests = ClientBuilder::recorded();
        self::assertCount(2, $telegramRequests);
        self::assertStringContainsString('RESOLVED', (string) $telegramRequests[1]->request->getBody());
        Http::assertSent(static fn($request): bool => ($request->data()['context']['alert_state'] ?? null) === 'resolved');
    }

    #[DataProvider('recoveryBlockers')]
    public function test_recovery_controls_are_enforced_before_real_channel_fan_out(string $blocker): void
    {
        $context = $this->entityContext();
        $dispatcher = $this->dispatcher();
        self::assertSame(['telegram', 'webhook'], $dispatcher->dispatchChannels('', '', $context));

        $key = (string) $context['template_key'];
        $policyService = app(NotificationPolicyService::class);
        $policy = $policyService->get($key);
        self::assertNotNull($policy);
        match ($blocker) {
            'disabled policy' => $policyService->save($key, [...$policy, 'enabled' => false], null),
            'resolved disabled' => $policyService->save($key, [...$policy, 'send_resolved' => false], null),
            'quiet mode' => app(SettingsService::class)->set('notifications.quiet_mode', true),
        };

        self::assertSame([], $dispatcher->dispatchChannels('', '', array_replace($context, ['alert_state' => 'resolved', 'severity' => 'info'])));
        self::assertCount(1, ClientBuilder::recorded());
        Http::assertNotSent(static fn($request): bool => ($request->data()['context']['alert_state'] ?? null) === 'resolved');
    }

    /** @return iterable<string, array{string}> */
    public static function recoveryBlockers(): iterable
    {
        yield 'disabled policy' => ['disabled policy'];
        yield 'resolved disabled' => ['resolved disabled'];
        yield 'quiet mode' => ['quiet mode'];
    }

    private function dispatcher(): AlertDispatcher
    {
        $telegram = new TelegramAlertNotifier(ClientBuilder::create()->withBaseUri('https://api.telegram.org/')->build());
        $channels = new AlertChannelDispatcher([
            'telegram' => new TelegramAlertChannel($telegram),
            'webhook' => new WebhookAlertChannel(),
        ]);

        return new AlertDispatcher($telegram, $channels);
    }

    /** @return array<string, mixed> */
    private function entityContext(): array
    {
        return [
            'template_key' => 'crawl.success_rate_low.performers',
            'rule' => 'success_rate:performers',
            'notification_cause' => 'success_rate:performers',
            'entity' => 'performers',
            'value' => 84.4,
            'threshold' => 85,
            'attempts' => 100,
            'success_rate' => 84.4,
            'minimum_rate' => 85,
            'window_minutes' => 15,
            'alert_state' => 'open',
            'severity' => 'warning',
            'notification_entity_alert' => true,
            'notification_initial_warning' => true,
        ];
    }
}

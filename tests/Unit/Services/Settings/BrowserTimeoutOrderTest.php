<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Settings;

use App\Services\Settings\TimeoutRelationshipValidator;
use InvalidArgumentException;
use Tests\TestCase;

/** Guards the order that stops the worker from abandoning a browser call the service is still running. */
final class BrowserTimeoutOrderTest extends TestCase
{
    /** @return array<string, int> */
    private static function defaults(): array
    {
        $browser = require dirname(__DIR__, 4) . '/config/javmeta_browser.php';

        return [
            'queue.worker_timeout' => 180,
            'timeouts.fetch_service_seconds' => 60,
            'worker.stop_grace_seconds' => 180,
            'queue.retry_after_seconds' => 200,
            'browser.gateway_client_timeout_ms' => $browser['gateway_client_timeout_ms'],
            'browser.gateway_wait_timeout_ms' => $browser['gateway_wait_timeout_ms'],
            'browser.playwright_request_timeout_ms' => $browser['playwright_request_timeout_ms'],
            'browser.flaresolverr_max_timeout_ms' => $browser['flaresolverr_max_timeout_ms'],
        ];
    }

    /** @param array<string, int> $overrides */
    private static function validate(array $overrides): void
    {
        $values = $overrides + self::defaults();
        (new TimeoutRelationshipValidator())->validate(static fn(string $key): int => $values[$key]);
    }

    public function test_the_shipped_defaults_keep_the_margin_between_service_gateway_and_client(): void
    {
        self::validate([]);
        $d = self::defaults();

        self::assertGreaterThanOrEqual(
            TimeoutRelationshipValidator::BROWSER_MARGIN_MS,
            $d['browser.gateway_wait_timeout_ms'] - max($d['browser.playwright_request_timeout_ms'], $d['browser.flaresolverr_max_timeout_ms']),
        );
        self::assertGreaterThanOrEqual(
            TimeoutRelationshipValidator::BROWSER_MARGIN_MS,
            $d['browser.gateway_client_timeout_ms'] - $d['browser.gateway_wait_timeout_ms'],
        );
    }

    public function test_a_gateway_wait_closer_than_the_margin_to_a_service_timeout_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::validate(['browser.gateway_wait_timeout_ms' => 99_999]);
    }

    public function test_a_client_timeout_closer_than_the_margin_to_the_gateway_wait_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::validate(['browser.gateway_client_timeout_ms' => 119_999]);
    }

    public function test_exactly_the_margin_is_accepted(): void
    {
        self::validate(['browser.gateway_wait_timeout_ms' => 100_000, 'browser.gateway_client_timeout_ms' => 110_000]);
        $this->addToAssertionCount(1);
    }
}

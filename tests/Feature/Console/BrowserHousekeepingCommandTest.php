<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BrowserHousekeepingCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_is_a_no_op_when_no_browser_service_is_configured(): void
    {
        config()->set(['javmeta_browser.flaresolverr_url' => '', 'javmeta_browser.playwright_url' => '']);
        Http::fake();

        $this->artisan('crawler:browser-housekeeping')->expectsOutputToContain('off or no browser service')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_reports_the_figures_and_can_run_twice(): void
    {
        Cache::setDefaultDriver('array');
        config()->set(['javmeta_browser.flaresolverr_url' => 'http://flare.test/v1', 'javmeta_browser.playwright_url' => 'http://pw.test']);
        Http::fake([
            'flare.test/*' => Http::response(['status' => 'ok', 'sessions' => ['a']]),
            'pw.test/health' => Http::response(['queued' => 2, 'in_flight' => 1, 'rss_mb' => 200]),
        ]);

        $this->artisan('crawler:browser-housekeeping')->assertSuccessful();
        $this->artisan('crawler:browser-housekeeping')->assertSuccessful();
    }
}

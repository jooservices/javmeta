<?php

declare(strict_types=1);

return [
    'flaresolverr_url' => '',
    'playwright_url' => '',
    'max_concurrency' => 2,
    'max_queue' => 100,
    'playwright_request_timeout_ms' => 90_000,
    'max_requests_per_browser' => 100,
    'flaresolverr_max_timeout_ms' => 60_000,
    'gateway_wait_timeout_ms' => 110_000,
    'gateway_client_timeout_ms' => 120_000,
    'housekeeping_enabled' => true,
    'session_max_age_minutes' => 10,
    'alert_sessions_open' => 20,
    'alert_playwright_queued' => 50,
    'alert_playwright_rss_mb' => 1500,
    'config_api_client_ms' => 5_000,
    'config_poll_interval_seconds' => 30,
];

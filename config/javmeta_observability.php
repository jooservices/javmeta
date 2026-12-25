<?php

declare(strict_types=1);

return [
    'fetch_attempts_retention_days' => 14,
    'egress_probe_urls' => [
        'https://ifconfig.me',
        'https://icanhazip.com',
        'https://checkip.amazonaws.com',
        'https://api.ipify.org',
    ],
    'egress_probe_interval_seconds' => 120,
    'browser_egress_probe_interval_seconds' => 900,
    'egress_probe_timeout_seconds' => 5,
    'egress_changes_stream' => 'xcrawler_logs',
    'record_egress_ip' => true,
    /** Seconds a stored slow figure is published before it is read again; 0 reads it on every run. */
    'conflict_rate_ttl_seconds' => 3600,
    'observations_1d_ttl_seconds' => 600,
    /** Metric families published by obs:publish-metrics; each can be switched off in the settings. */
    'families' => [
        'fetch' => true,
        'queue' => true,
        'workers' => true,
        'politeness' => true,
        'feed' => true,
        'host' => true,
        'quality' => true,
        'browser' => true,
    ],
];

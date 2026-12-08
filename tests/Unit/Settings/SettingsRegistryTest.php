<?php

declare(strict_types=1);

namespace Tests\Unit\Settings;

use Illuminate\Support\Arr;
use Tests\TestCase;

final class SettingsRegistryTest extends TestCase
{
    public function test_every_registered_setting_has_a_default_type_range_and_vietnamese_copy(): void
    {
        $schema = config('javmeta_settings');
        $this->assertIsArray($schema['groups'] ?? null);
        $this->assertIsArray($schema['definitions'] ?? null);

        foreach ($schema['definitions'] as $key => $definition) {
            $this->assertArrayHasKey($definition['group'], $schema['groups'], $key);
            $this->assertNotSame('', trim((string) ($definition['label'] ?? '')), $key . ' label');
            $this->assertNotSame('', trim((string) ($definition['description'] ?? '')), $key . ' description');
            if (str_starts_with($key, 'normalization.')) {
                $this->assertMatchesRegularExpression('/[ăâđêôơưàáảãạằắẳẵặầấẩẫậèéẻẽẹềếểễệìíỉĩịòóỏõọồốổỗộờớởỡợùúủũụừứửữựỳýỷỹỵ]/iu', $definition['label'] . ' ' . $definition['description'], $key . ' Vietnamese UI text');
            } elseif (! str_starts_with($key, 'alerts.entity_')) {
                $this->assertMatchesRegularExpression('/[ăâđêôơưàáảãạằắẳẵặầấẩẫậèéẻẽẹềếểễệìíỉĩịòóỏõọồốổỗộờớởỡợùúủũụừứửữựỳýỷỹỵ]/iu', $definition['description'], $key . ' Vietnamese description');
            }
            $this->assertContains($definition['type'], ['bool', 'int', 'float', 'string', 'secret', 'int_list', 'string_list', 'json'], $key . ' type');
            $this->assertNotEmpty($definition['config'] ?? [], $key . ' config mapping');

            foreach ($definition['config'] as $configKey) {
                $this->assertTrue(Arr::has(config()->all(), $configKey), $key . ' default missing at ' . $configKey);
            }

            if (in_array($definition['type'], ['int', 'float'], true)) {
                $this->assertArrayHasKey('min', $definition, $key . ' minimum');
                $this->assertArrayHasKey('max', $definition, $key . ' maximum');
                $this->assertLessThanOrEqual($definition['max'], $definition['min'], $key . ' range');
            } elseif ($definition['type'] === 'json') {
                $this->assertNotEmpty($definition['shape'] ?? [], $key . ' JSON shape');
            } elseif (in_array($definition['type'], ['string', 'secret', 'int_list', 'string_list'], true)) {
                $this->assertGreaterThan(0, $schema['validation']['max_text_length'] ?? 0, $key . ' text range');
                $this->assertGreaterThan(0, $schema['validation']['max_list_items'] ?? 0, $key . ' list range');
            }
        }
    }

    public function test_fetch_method_learning_settings_are_registered(): void
    {
        $definitions = config('javmeta_settings.definitions');

        foreach ([
            'timeouts.playwright_seconds',
            'crawl.fetch_method_window_size',
            'crawl.fetch_method_failure_threshold',
            'crawl.fetch_method_window_ttl_seconds',
            'crawl.fetch_method_preference_ttl_seconds',
            'crawl.fetch_method_probe_interval',
        ] as $key) {
            self::assertArrayHasKey($key, $definitions);
        }
    }

    public function test_entity_alert_settings_are_registered_with_expected_defaults(): void
    {
        $definitions = config('javmeta_settings.definitions');

        foreach ([
            'alerts.entity_rules_enabled',
            'alerts.entity_success_rate_min_percent',
            'alerts.entity_blocked_ratio_max_percent',
            'alerts.entity_min_attempts_in_window',
        ] as $key) {
            self::assertArrayHasKey($key, $definitions);
            self::assertSame('alerts', $definitions[$key]['group']);
        }

        self::assertTrue(config('javmeta_alerts.entity_rules_enabled'));
        self::assertNull(config('javmeta_alerts.entity_success_rate_min_percent'));
        self::assertNull(config('javmeta_alerts.entity_blocked_ratio_max_percent'));
        self::assertSame(50, config('javmeta_alerts.entity_min_attempts_in_window'));
        self::assertSame(85, app(\App\Services\Settings\SettingsService::class)->defaultValue('alerts.entity_success_rate_min_percent'));
        self::assertSame(10, app(\App\Services\Settings\SettingsService::class)->defaultValue('alerts.entity_blocked_ratio_max_percent'));
    }

    public function test_feed_diagnostics_settings_are_registered_and_enabled_by_default(): void
    {
        $definitions = config('javmeta_settings.definitions');

        self::assertArrayHasKey('queue.feed_diagnostics.enabled', $definitions);
        self::assertArrayHasKey('queue.feed_diagnostics.retention_minutes', $definitions);
        self::assertTrue(config('javmeta_queues.feed_diagnostics.enabled'));
        self::assertSame(120, config('javmeta_queues.feed_diagnostics.retention_minutes'));
        self::assertSame(3, $definitions['queue.feed_diagnostics.retention_minutes']['min']);
    }

    public function test_source_gap_overrides_setting_is_registered_as_a_json_map(): void
    {
        $definitions = config('javmeta_settings.definitions');
        $definition = $definitions['crawl.source_gap_overrides'];

        self::assertSame('json', $definition['type']);
        self::assertSame('source_gap_override_map', $definition['shape']);
        self::assertSame(['javmeta_queues.source_gap_overrides'], $definition['config']);
        self::assertSame(10000, $definition['max_length']);
        self::assertSame([], config('javmeta_queues.source_gap_overrides'));
    }

    public function test_latency_gap_settings_are_registered_in_the_crawl_group_and_default_off(): void
    {
        $definitions = config('javmeta_settings.definitions');

        foreach ([
            'crawl.latency_gap.enabled',
            'crawl.latency_gap.sample_window_size',
            'crawl.latency_gap.sustained_samples',
            'crawl.latency_gap.slow_threshold_ms',
            'crawl.latency_gap.healthy_threshold_ms',
            'crawl.latency_gap.increase_percent',
            'crawl.latency_gap.recovery_percent',
            'crawl.latency_gap.window_ttl_seconds',
        ] as $key) {
            self::assertArrayHasKey($key, $definitions);
            self::assertSame('crawl', $definitions[$key]['group']);
        }

        self::assertSame(['javmeta_queues.latency_gap.enabled'], $definitions['crawl.latency_gap.enabled']['config']);
        self::assertFalse(config('javmeta_queues.latency_gap.enabled'));
        self::assertSame(10, config('javmeta_queues.latency_gap.sample_window_size'));
        self::assertSame(8, config('javmeta_queues.latency_gap.sustained_samples'));
        self::assertSame(2000, config('javmeta_queues.latency_gap.slow_threshold_ms'));
        self::assertSame(1000, config('javmeta_queues.latency_gap.healthy_threshold_ms'));
        self::assertSame(15, config('javmeta_queues.latency_gap.increase_percent'));
        self::assertSame(5, config('javmeta_queues.latency_gap.recovery_percent'));
        self::assertSame(3600, config('javmeta_queues.latency_gap.window_ttl_seconds'));
    }

    public function test_egress_observability_settings_are_registered_with_safe_defaults(): void
    {
        $definitions = config('javmeta_settings.definitions');

        foreach ([
            'observability.egress_probe_urls',
            'observability.egress_probe_interval_seconds',
            'observability.browser_egress_probe_interval_seconds',
            'observability.egress_probe_timeout_seconds',
            'observability.egress_changes_stream',
            'observability.record_egress_ip',
        ] as $key) {
            self::assertArrayHasKey($key, $definitions);
            self::assertSame('observability', $definitions[$key]['group']);
        }

        self::assertSame(120, config('javmeta_observability.egress_probe_interval_seconds'));
        self::assertSame(900, config('javmeta_observability.browser_egress_probe_interval_seconds'));
        self::assertSame(5, config('javmeta_observability.egress_probe_timeout_seconds'));
        self::assertSame('xcrawler_logs', config('javmeta_observability.egress_changes_stream'));
        self::assertTrue(config('javmeta_observability.record_egress_ip'));
        self::assertSame([
            'https://ifconfig.me',
            'https://icanhazip.com',
            'https://checkip.amazonaws.com',
            'https://api.ipify.org',
        ], config('javmeta_observability.egress_probe_urls'));
    }

    public function test_performer_normalization_settings_expose_canonical_allowlists_and_japan_locations(): void
    {
        $definitions = config('javmeta_settings.definitions');
        self::assertSame('Performer normalization', config('javmeta_settings.groups.normalization'));
        self::assertSame(['A', 'B', 'O', 'AB'], $definitions['normalization.blood_types']['item_options']);
        self::assertSame(range('A', 'K'), $definitions['normalization.cups']['item_options']);
        self::assertSame('performer_field_ranges', $definitions['normalization.field_ranges']['shape']);
        self::assertSame('performer_location_aliases', $definitions['normalization.location_aliases']['shape']);
        self::assertGreaterThan(6000, count(config('javmeta_japan_locations')));
    }
}

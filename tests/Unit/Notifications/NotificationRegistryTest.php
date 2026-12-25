<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Services\Notifications\NotificationRegistry;
use App\Services\Observability\ObservabilityImporter;
use PHPUnit\Framework\TestCase;

final class NotificationRegistryTest extends TestCase
{
    public function test_every_notification_has_defaults_and_samples_for_every_placeholder(): void
    {
        $registry = new NotificationRegistry();
        $definitions = $registry->all();

        self::assertNotEmpty($definitions);

        foreach ($definitions as $key => $definition) {
            self::assertNotSame('', $definition['name'], $key);
            self::assertNotSame('', $definition['usage'], $key);
            self::assertContains($definition['channel'], ['telegram', 'webhook', 'openobserve'], $key);
            self::assertNotSame('', $definition['title_template'], $key);
            self::assertNotSame('', $definition['body_template'], $key);
            self::assertNotEmpty($definition['variables'], $key);

            $samples = [];
            foreach ($definition['variables'] as $variable) {
                self::assertArrayHasKey('name', $variable, $key);
                self::assertArrayHasKey('sample', $variable, $key);
                $samples[$variable['name']] = $variable['sample'];
            }

            preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $definition['title_template'] . $definition['body_template'], $matches);
            self::assertSame([], array_values(array_diff(array_unique($matches[1]), array_keys($samples))), $key);
        }
    }

    public function test_source_circuit_notification_explains_automatic_resume_in_english(): void
    {
        $definition = (new NotificationRegistry())->all()['crawl.source_circuit_open'];

        self::assertStringContainsString('Source {source_slug}', $definition['body_template']);
        self::assertStringContainsString('paused', $definition['body_template']);
        self::assertStringContainsString('resume automatically', $definition['body_template']);
    }

    public function test_openobserve_telegram_templates_use_only_supported_placeholders_and_informative_fields(): void
    {
        $registry = new NotificationRegistry();
        $definitions = $registry->all();
        $expectedPrefixes = [
            'openobserve.telegram_warning' => '[XCrawler][WARNING]',
            'openobserve.telegram_critical' => '[XCrawler][CRITICAL]',
        ];
        $supported = ObservabilityImporter::SUPPORTED_TEMPLATE_PLACEHOLDERS;

        foreach ($expectedPrefixes as $key => $prefix) {
            $definition = $definitions[$key];
            $fullText = $definition['title_template'] . "\n" . $definition['body_template'];
            self::assertSame($prefix . ' {alert_name}', $definition['title_template'], $key);
            self::assertStringNotContainsString('{{', $fullText, $key);
            self::assertStringNotContainsString('{rows}', $definition['body_template'], $key);
            self::assertStringContainsString('{stream_name}', $definition['body_template'], $key);
            self::assertStringContainsString('{alert_agg_value}', $definition['body_template'], $key);
            self::assertStringContainsString('{alert_operator}', $definition['body_template'], $key);
            self::assertStringContainsString('{alert_threshold}', $definition['body_template'], $key);
            self::assertStringContainsString('{alert_trigger_time_str}', $definition['body_template'], $key);
            self::assertStringContainsString('{alert_description}', $definition['body_template'], $key);

            preg_match_all('/\{([^{}]+)\}/', $fullText, $matches);
            foreach ($matches[1] as $placeholder) {
                self::assertContains($placeholder, $supported, "{$key} uses unsupported placeholder {$placeholder}");
            }

            $sampleKeys = array_keys($registry->samples($key));
            self::assertSame([], array_values(array_diff($sampleKeys, $supported)), $key);
            self::assertNotContains('rows', $sampleKeys, $key);
        }
    }
}

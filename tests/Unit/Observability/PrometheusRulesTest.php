<?php

declare(strict_types=1);

namespace Tests\Unit\Observability;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class PrometheusRulesTest extends TestCase
{
    public function test_every_prometheus_rule_file_parses_and_every_alert_has_an_expression_and_a_severity(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/ops/monitoring/prometheus/rules/*.yml') ?: [];
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $document = Yaml::parseFile($file);
            self::assertIsArray($document['groups'] ?? null, basename($file));
            foreach ($document['groups'] as $group) {
                self::assertNotSame('', (string) ($group['name'] ?? ''), basename($file));
                foreach ($group['rules'] ?? [] as $rule) {
                    if (! isset($rule['alert'])) {
                        continue;
                    }
                    self::assertNotSame('', trim((string) ($rule['expr'] ?? '')), basename($file) . ' ' . $rule['alert']);
                    self::assertNotSame('', (string) ($rule['labels']['severity'] ?? ''), basename($file) . ' ' . $rule['alert']);
                }
            }
        }
    }

    public function test_the_fleet_rule_file_covers_the_nodes_and_the_browser_stack(): void
    {
        $document = Yaml::parseFile(dirname(__DIR__, 3) . '/ops/monitoring/prometheus/rules/09-xcrawler.yml');
        $alerts = [];
        foreach ($document['groups'] as $group) {
            foreach ($group['rules'] as $rule) {
                $alerts[] = $rule['alert'];
            }
        }

        self::assertContains('XcrawlerNodeDown', $alerts);
        self::assertContains('XcrawlerBrowserChromeProcessesHigh', $alerts);
    }
}

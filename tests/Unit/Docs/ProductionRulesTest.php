<?php

declare(strict_types=1);

namespace Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

final class ProductionRulesTest extends TestCase
{
    private const FILE = '/docs/03-operations/production-rules.md';

    public function test_the_production_rules_state_that_nothing_is_switched_off_without_the_owner(): void
    {
        $rules = $this->rules();

        self::assertStringContainsString('never switched off', $rules);
        self::assertStringContainsString('owner', $rules);
    }

    public function test_sentry_is_a_mandatory_component_with_the_project_names(): void
    {
        $rules = $this->rules();

        self::assertStringContainsString('Sentry is mandatory', $rules);
        self::assertStringContainsString('xcrawler', $rules);
        self::assertStringContainsString('xcrawler_staging', $rules);
    }

    public function test_the_rules_name_the_gates_that_enforce_them(): void
    {
        $rules = $this->rules();

        self::assertStringContainsString('deploy/manifest.json', $rules);
        self::assertStringContainsString('staging:readiness', $rules);
        self::assertStringContainsString('SKIP', $rules);
    }

    private function rules(): string
    {
        $path = dirname(__DIR__, 3) . self::FILE;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}

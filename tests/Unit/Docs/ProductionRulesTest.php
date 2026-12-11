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

    public function test_sentry_is_a_mandatory_component_with_one_project_for_every_environment(): void
    {
        $rules = $this->rules();

        self::assertStringContainsString('Sentry is mandatory', $rules);
        self::assertStringContainsString('One Sentry project, `xcrawler`', $rules);
        self::assertStringNotContainsString('xcrawler_staging', $rules);
        self::assertStringContainsString('environment:production', $rules);
        foreach (['production', 'staging', 'uat'] as $environment) {
            self::assertStringContainsString('`' . $environment . '`', $rules);
        }
    }

    public function test_the_rules_warn_that_the_manifest_default_is_production(): void
    {
        $rules = $this->rules();

        self::assertStringContainsString('manifest default of `SENTRY_ENVIRONMENT` is `production`', $rules);
        self::assertStringContainsString('None of them checks the value of `SENTRY_ENVIRONMENT`', $rules);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function environmentDocuments(): array
    {
        return [
            'environments' => ['/docs/03-operations/environments.md'],
            'monitoring' => ['/docs/03-operations/monitoring.md'],
            'sentry provisioning' => ['/deploy/production/provision/sentry.md'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('environmentDocuments')]
    public function test_the_other_documents_state_the_same_environments(string $file): void
    {
        $path = dirname(__DIR__, 3) . $file;
        self::assertFileExists($path);
        $text = (string) file_get_contents($path);

        self::assertStringContainsString('xcrawler', $text);
        self::assertStringNotContainsString('xcrawler_staging', $text);
        self::assertStringContainsString('staging', $text);
        self::assertStringContainsString('uat', $text);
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

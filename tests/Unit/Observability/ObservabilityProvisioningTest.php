<?php

declare(strict_types=1);

namespace Tests\Unit\Observability;

use App\Services\Observability\ObservabilityComparator;
use App\Services\Observability\ObservabilityVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use JOOservices\Client\Client\ClientBuilder;
use JOOservices\Client\Testing\TestResponse;
use JOOservices\Client\Testing\TestResponseSequence;
use Tests\TestCase;

final class ObservabilityProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ClientBuilder::clearFake();

        parent::tearDown();
    }

    public function test_second_run_is_a_no_op_when_all_resources_already_match(): void
    {
        $this->configureImporter();
        $dashboards = $this->committedDashboards();
        $alerts = $this->committedAlerts();
        $templates = $this->expectedTemplates();
        $destinations = $this->expectedDestinations();

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [[], $templates]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [[], $destinations]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            ['dashboards' => []],
            [
                'dashboards' => array_map(
                    static fn(array $d, int $index): array => $index === 0
                        ? [
                            ...$d['definition'],
                            'dashboard_id' => $d['id'],
                            'hash' => $d['id'] . '-hash',
                            'folder_id' => 'default',
                        ]
                        : [
                            'dashboard_id' => $d['id'],
                            'title' => $d['definition']['title'],
                            'hash' => $d['id'] . '-hash',
                            'folder_id' => 'default',
                        ],
                    $dashboards,
                    array_keys($dashboards),
                ),
            ],
        ]);
        foreach (array_slice($dashboards, 1) as $dashboard) {
            $this->respond('GET', '/api/javmeta_it/dashboards/' . $dashboard['id'], [
                [
                    'version' => $dashboard['definition']['version'],
                    'v' . $dashboard['definition']['version'] => [
                        ...$dashboard['definition'],
                        'dashboardId' => $dashboard['id'],
                        'owner' => 'root@example.test',
                    ],
                ],
            ]);
        }
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [
            ['list' => []],
            [
                'list' => array_map(
                    static fn(array $a): array => [
                        ...$a['definition'],
                        'alert_id' => $a['id'],
                        'org_id' => 'javmeta_it',
                    ],
                    $alerts,
                ),
            ],
        ]);

        $this->respond('POST', '/api/javmeta_it/alerts/templates', [[], []]);
        $this->respond('POST', '/api/javmeta_it/alerts/destinations', [[], []]);
        $this->respond('POST', '/api/javmeta_it/dashboards', array_fill(0, count($dashboards), []));
        $this->respond('POST', '/api/v2/javmeta_it/alerts', array_fill(0, count($alerts), []));

        $this->artisan('observability:import')
            ->expectsOutputToContain(sprintf(
                'Imported %d dashboards and %d alerts (created %d dashboards, %d alerts; updated 0 dashboards, 0 alerts; unchanged 0 dashboards, 0 alerts).',
                count($dashboards),
                count($alerts),
                count($dashboards),
                count($alerts),
            ))
            ->assertSuccessful();

        $writesAfterFirstRun = $this->writeRequestCount();
        self::assertSame(2 + 2 + count($dashboards) + count($alerts), $writesAfterFirstRun);

        $this->artisan('observability:import')
            ->expectsOutputToContain(sprintf(
                'No changes: %d dashboards and %d alerts are already up to date.',
                count($dashboards),
                count($alerts),
            ))
            ->assertSuccessful();

        self::assertSame($writesAfterFirstRun, $this->writeRequestCount());
    }

    public function test_verify_exits_zero_on_a_complete_installation_without_telegram_secrets(): void
    {
        $this->configureImporter(includeTelegram: false);
        $dashboards = $this->committedDashboards();
        $alerts = $this->committedAlerts();

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [$this->expectedTemplates()]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [$this->expectedDestinations()]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            [
                'dashboards' => array_map(
                    static fn(array $d): array => [
                        'dashboard_id' => $d['id'],
                        'title' => $d['definition']['title'],
                        'hash' => $d['id'] . '-hash',
                        'folder_id' => 'default',
                    ],
                    $dashboards,
                ),
            ],
        ]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [
            [
                'list' => array_map(
                    static fn(array $a): array => [
                        ...$a['definition'],
                        'alert_id' => $a['id'],
                    ],
                    $alerts,
                ),
            ],
        ]);

        $this->artisan('observability:import', ['--verify' => true])
            ->expectsOutputToContain(sprintf(
                'Verified %d dashboards and %d alerts: all present, enabled, and routed.',
                count($dashboards),
                count($alerts),
            ))
            ->assertSuccessful();

        self::assertSame(0, $this->writeRequestCount());
    }

    public function test_verify_names_missing_rule_disabled_rule_missing_dashboard_and_placeholder_destination(): void
    {
        $this->configureImporter(includeTelegram: false);
        $dashboards = $this->committedDashboards();
        $alerts = $this->committedAlerts();

        $installedDashboards = array_values(array_filter(
            $dashboards,
            static fn(array $d): bool => $d['definition']['title'] !== 'JAVMETA Operations',
        ));
        $installedAlerts = [];
        foreach ($alerts as $alert) {
            if ($alert['definition']['name'] === 'javmeta_dependency_down') {
                continue;
            }
            $row = [...$alert['definition'], 'alert_id' => $alert['id']];
            if ($row['name'] === 'javmeta_api_p95_high') {
                $row['enabled'] = false;
            }
            $installedAlerts[] = $row;
        }

        $destinations = $this->expectedDestinations();
        $destinations[0]['url'] = 'https://example.invalid/replace-with-token';

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [$this->expectedTemplates()]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [$destinations]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            [
                'dashboards' => array_map(
                    static fn(array $d): array => [
                        'dashboard_id' => $d['id'],
                        'title' => $d['definition']['title'],
                    ],
                    $installedDashboards,
                ),
            ],
        ]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [['list' => $installedAlerts]]);

        $this->artisan('observability:import', ['--verify' => true])
            ->expectsOutputToContain('Missing dashboards: JAVMETA Operations')
            ->expectsOutputToContain('Missing rules: javmeta_dependency_down')
            ->expectsOutputToContain('Disabled rules: javmeta_api_p95_high')
            ->expectsOutputToContain('Unrouted rules:')
            ->expectsOutputToContain('Placeholder destinations:')
            ->expectsOutputToContain('javmeta_telegram')
            ->assertFailed();
    }

    public function test_verify_hydrates_summary_alerts_and_handles_missing_openobserve_config(): void
    {
        $this->configureImporter(includeTelegram: false);
        $dashboards = $this->committedDashboards();
        $alerts = $this->committedAlerts();

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [$this->expectedTemplates()]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [$this->expectedDestinations()]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            [
                'dashboards' => array_map(
                    static fn(array $d): array => ['dashboard_id' => $d['id'], 'title' => $d['definition']['title']],
                    $dashboards,
                ),
            ],
        ]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [
            [
                'list' => array_map(
                    static fn(array $a): array => ['alert_id' => $a['id'], 'name' => $a['definition']['name']],
                    $alerts,
                ),
            ],
        ]);
        foreach ($alerts as $alert) {
            $this->respond('GET', '/api/v2/javmeta_it/alerts/' . $alert['id'], [
                [...$alert['definition'], 'alert_id' => $alert['id']],
            ]);
        }

        $this->artisan('observability:import', ['--verify' => true])->assertSuccessful();

        Log::shouldReceive('error')
            ->once()
            ->withArgs(static fn(string $message, array $context): bool => $message === 'OpenObserve observability verification failed.'
                && str_contains((string) ($context['error'] ?? ''), 'Missing required observability importer configuration'))
            ->andReturnNull();

        config()->set(['openobserve.url' => '', 'openobserve.password' => '']);
        $this->artisan('observability:import', ['--verify' => true])
            ->expectsOutputToContain('Missing required observability importer configuration')
            ->assertFailed();
    }

    public function test_verify_logs_structured_drift_details_on_failure(): void
    {
        $this->configureImporter();

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [[]]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [[]]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [['dashboards' => []]]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [['list' => []]]);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(static fn(string $message, array $context): bool => $message === 'OpenObserve observability verification failed.'
                && is_array($context['missing_dashboards'] ?? null)
                && $context['missing_dashboards'] !== []
                && is_array($context['missing_rules'] ?? null)
                && $context['missing_rules'] !== [])
            ->andReturnNull();

        $this->artisan('observability:import', ['--verify' => true])
            ->expectsOutputToContain('OpenObserve observability verification failed.')
            ->assertFailed();
    }

    public function test_dry_run_prints_every_resource_without_leaking_secrets_and_rejects_verify_combo(): void
    {
        $this->configureImporter();

        $this->artisan('observability:import', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: would upsert 2 templates, 2 destinations')
            ->expectsOutputToContain('template: javmeta_telegram (severity=WARNING)')
            ->expectsOutputToContain('template: javmeta_telegram_critical (severity=CRITICAL)')
            ->expectsOutputToContain('destination: javmeta_telegram -> https://api.telegram.org/bot<redacted>/sendMessage')
            ->expectsOutputToContain('dashboard: JAVMETA Operations (operations.json)')
            ->expectsOutputToContain('alert: javmeta_dependency_down (stream=metrics:javmeta_dep_up, destinations=javmeta_telegram, enabled=true)')
            ->doesntExpectOutputToContain('12345:unit-test-token')
            ->doesntExpectOutputToContain('unit-test-chat')
            ->assertSuccessful();

        self::assertSame([], ClientBuilder::recorded());

        $this->artisan('observability:import', ['--dry-run' => true, '--verify' => true])
            ->expectsOutputToContain('cannot be used together')
            ->assertFailed();
    }

    public function test_comparator_covers_matching_and_placeholder_detection_edge_cases(): void
    {
        $comparator = new ObservabilityComparator();

        self::assertTrue($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"chat_id":"1","text":"hi"}'],
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"text":"hi","chat_id":"1"}', 'isDefault' => false],
        ));
        self::assertFalse($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"chat_id":"1","text":"hi"}'],
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"chat_id":"1","text":"hi","parse_mode":"HTML"}'],
        ));
        self::assertFalse($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"blocks":[{"text":"hi"}]}'],
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => '{"blocks":[{"text":"hi","extra":true}]}'],
        ));
        self::assertTrue($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => 'plain-body'],
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => 'plain-body'],
        ));
        self::assertFalse($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => 'plain-body'],
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => null],
        ));
        self::assertFalse($comparator->templateMatches(
            ['name' => 't', 'title' => 'T', 'type' => 'http', 'body' => 'a'],
            ['name' => 't', 'title' => 'Other', 'type' => 'http', 'body' => 'a'],
        ));

        self::assertTrue($comparator->destinationMatches(
            ['name' => 'd', 'url' => 'https://api.telegram.org/botabc/sendMessage', 'method' => 'post', 'type' => 'http', 'template' => 't', 'skip_tls_verify' => false],
            ['name' => 'd', 'url' => 'https://api.telegram.org/botabc/sendMessage', 'method' => 'POST', 'type' => 'http', 'template' => 't'],
        ));
        self::assertFalse($comparator->destinationMatches(
            ['name' => 'd', 'url' => 'https://api.telegram.org/botabc/sendMessage', 'method' => 'post', 'type' => 'http', 'template' => 't', 'skip_tls_verify' => false],
            ['name' => 'd', 'url' => 'https://api.telegram.org/botabc/sendMessage', 'method' => 'GET', 'type' => 'http', 'template' => 't'],
        ));

        self::assertTrue($comparator->dashboardMatches(
            ['version' => 8, 'title' => 'D', 'tabs' => [['id' => 't1', 'weight' => 1.0]]],
            ['version' => 8, 'v8' => ['title' => 'D', 'tabs' => [['id' => 't1', 'weight' => 1, 'extra' => true]]]],
        ));
        self::assertTrue($comparator->dashboardMatches(
            ['title' => 'D', 'tabs' => [['id' => 't1']]],
            ['title' => 'D', 'tabs' => [['id' => 't1']]],
        ));
        self::assertFalse($comparator->dashboardMatches(['title' => 'D', 'tabs' => []], ['title' => 'D']));
        self::assertFalse($comparator->alertMatches(
            ['name' => 'a', 'destinations' => ['d1', 'd2']],
            ['name' => 'a', 'destinations' => ['d1']],
        ));
        self::assertFalse($comparator->alertMatches(
            ['name' => 'a', 'destinations' => ['d1']],
            ['name' => 'a', 'destinations' => ['d2']],
        ));
        self::assertFalse($comparator->alertMatches(
            ['name' => 'a', 'enabled' => true],
            ['name' => 'a'],
        ));

        self::assertNotNull($comparator->destinationProblem(['url' => '']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'http:///missing-host']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'ftp://api.telegram.org/bot123/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://oo.local.invalid/hook']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/bot/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/bot<TOKEN>/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/botreplace-with-token/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/botabc/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://example.com/bot12345:valid_token/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage?chat_id=todo']));
        self::assertNotNull($comparator->destinationProblem(['url' => 'https://hooks.internal/replace-with-hook']));
        self::assertNull($comparator->destinationProblem(['url' => 'https://hooks.internal/alerts']));
        self::assertNull($comparator->destinationProblem(['url' => 'https://api.telegram.org/bot12345:AAH_toDo_your-changeme/sendMessage']));
        self::assertNotNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'missing'],
            null,
        ));
        self::assertNotNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'empty'],
            ['name' => 'empty', 'body' => ''],
        ));
        self::assertNotNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'bad_chat'],
            ['name' => 'bad_chat', 'body' => '{"chat_id":"replace-with-chat","text":"ok"}'],
        ));
        self::assertNotNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'blank_chat'],
            ['name' => 'blank_chat', 'body' => '{"chat_id":"   ","text":"ok"}'],
        ));
        self::assertNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage'],
            null,
        ));
        self::assertNull($comparator->destinationProblem(
            ['url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'ok'],
            ['name' => 'ok', 'body' => '{"chat_id":"-100123","text":"{{.alert_name}}"}'],
        ));
    }

    public function test_verifier_detects_unrouted_rules_for_empty_missing_and_unknown_destinations(): void
    {
        $verifier = new ObservabilityVerifier();
        $report = $verifier->verify(
            expectedDashboards: [['title' => 'Dash A']],
            expectedAlerts: [
                ['name' => 'rule_empty', 'enabled' => true, 'destinations' => ['javmeta_telegram']],
                ['name' => 'rule_wrong_dest', 'enabled' => true, 'destinations' => ['javmeta_telegram']],
                ['name' => 'rule_unknown_dest', 'enabled' => true, 'destinations' => ['ghost_dest']],
            ],
            installedDashboards: [['title' => 'Dash A']],
            installedAlerts: [
                ['name' => 'rule_empty', 'enabled' => true, 'destinations' => null],
                ['name' => 'rule_wrong_dest', 'enabled' => true, 'destinations' => ['other_valid']],
                ['name' => 'rule_unknown_dest', 'enabled' => true, 'destinations' => ['ghost_dest']],
            ],
            installedDestinations: [
                ['name' => 'other_valid', 'url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'ok'],
            ],
            installedTemplates: [
                ['name' => 'ok', 'body' => '{"chat_id":"-100123","text":"ok"}'],
            ],
        );

        self::assertFalse($report['ok']);
        self::assertSame([], $report['missing_dashboards']);
        self::assertSame([], $report['missing_rules']);
        self::assertSame([], $report['disabled_rules']);
        self::assertCount(3, $report['unrouted_rules']);
        self::assertStringContainsString('no destinations configured', $report['unrouted_rules'][0]['reason']);
        self::assertStringContainsString('missing required destination "javmeta_telegram"', $report['unrouted_rules'][1]['reason']);
        self::assertStringContainsString('destination "ghost_dest" does not exist', $report['unrouted_rules'][2]['reason']);
    }

    public function test_verifier_applies_default_destination_when_definition_omits_destinations(): void
    {
        $verifier = new ObservabilityVerifier();
        $destinations = [
            ['name' => 'other_valid', 'url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'ok'],
            ['name' => 'javmeta_telegram', 'url' => 'https://api.telegram.org/bot12345:valid_token/sendMessage', 'template' => 'ok'],
        ];
        $templates = [
            ['name' => 'ok', 'body' => '{"chat_id":"-100123","text":"ok"}'],
        ];

        $wrongRoute = $verifier->verify(
            expectedDashboards: [['title' => 'Dash A']],
            expectedAlerts: [['name' => 'rule_default_dest', 'enabled' => true]],
            installedDashboards: [['title' => 'Dash A']],
            installedAlerts: [['name' => 'rule_default_dest', 'enabled' => true, 'destinations' => ['other_valid']]],
            installedDestinations: $destinations,
            installedTemplates: $templates,
        );

        self::assertFalse($wrongRoute['ok']);
        self::assertCount(1, $wrongRoute['unrouted_rules']);
        self::assertStringContainsString(
            'missing required destination "javmeta_telegram"',
            $wrongRoute['unrouted_rules'][0]['reason'],
        );

        $expectedRoute = $verifier->verify(
            expectedDashboards: [['title' => 'Dash A']],
            expectedAlerts: [['name' => 'rule_default_dest', 'enabled' => true]],
            installedDashboards: [['title' => 'Dash A']],
            installedAlerts: [['name' => 'rule_default_dest', 'enabled' => true, 'destinations' => ['javmeta_telegram']]],
            installedDestinations: $destinations,
            installedTemplates: $templates,
        );

        self::assertTrue($expectedRoute['ok']);
        self::assertSame([], $expectedRoute['unrouted_rules']);
    }

    /** @return list<array{id: string, definition: array<string, mixed>}> */
    private function committedDashboards(): array
    {
        $paths = glob(base_path('deploy/observability/dashboards/*.json')) ?: [];
        sort($paths, SORT_STRING);
        $items = [];
        foreach ($paths as $path) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $items[] = ['id' => basename($path, '.json') . '-id', 'definition' => $decoded];
        }

        return $items;
    }

    /** @return list<array{id: string, definition: array<string, mixed>}> */
    private function committedAlerts(): array
    {
        $paths = glob(base_path('deploy/observability/alerts/*.json')) ?: [];
        sort($paths, SORT_STRING);
        $items = [];
        foreach ($paths as $path) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $items[] = ['id' => basename($path, '.json') . '-id', 'definition' => $decoded];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function expectedTemplates(): array
    {
        return [
            [
                'name' => 'javmeta_telegram',
                'title' => 'JAVMETA Telegram warning alert',
                'type' => 'http',
                'body' => json_encode([
                    'chat_id' => 'unit-test-chat',
                    'text' => "[XCrawler][WARNING] {alert_name}\n"
                        . "Stream: {stream_name}\n"
                        . "Value: {alert_agg_value} ({alert_operator} {alert_threshold})\n"
                        . "Time: {alert_trigger_time_str}\n"
                        . '{alert_description}',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ],
            [
                'name' => 'javmeta_telegram_critical',
                'title' => 'JAVMETA Telegram critical alert',
                'type' => 'http',
                'body' => json_encode([
                    'chat_id' => 'unit-test-chat',
                    'text' => "[XCrawler][CRITICAL] {alert_name}\n"
                        . "Stream: {stream_name}\n"
                        . "Value: {alert_agg_value} ({alert_operator} {alert_threshold})\n"
                        . "Time: {alert_trigger_time_str}\n"
                        . '{alert_description}',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function expectedDestinations(): array
    {
        return [
            [
                'name' => 'javmeta_telegram',
                'url' => 'https://api.telegram.org/bot12345:unit-test-token/sendMessage',
                'method' => 'post',
                'type' => 'http',
                'template' => 'javmeta_telegram',
                'skip_tls_verify' => false,
            ],
            [
                'name' => 'javmeta_telegram_critical',
                'url' => 'https://api.telegram.org/bot12345:unit-test-token/sendMessage',
                'method' => 'post',
                'type' => 'http',
                'template' => 'javmeta_telegram_critical',
                'skip_tls_verify' => false,
            ],
        ];
    }

    private function writeRequestCount(): int
    {
        $writes = 0;
        foreach (ClientBuilder::recorded() as $record) {
            if (in_array($record->request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $writes++;
            }
        }

        return $writes;
    }

    /** @param list<array<array-key, mixed>> $responses */
    private function respond(string $method, string $path, array $responses, int $status = 200): void
    {
        $sequence = new TestResponseSequence();
        foreach ($responses as $response) {
            $sequence->push(TestResponse::json($response, $status));
        }

        ClientBuilder::respond($method, $path, $sequence);
    }

    private function configureImporter(bool $includeTelegram = true): void
    {
        config()->set([
            'openobserve.url' => 'https://openobserve.test',
            'openobserve.org' => 'javmeta_it',
            'openobserve.email' => 'unit@example.test',
            'openobserve.password' => 'unit-test-password',
            'openobserve.timeout' => 1,
            'laravel-notifications.channels.telegram.bot_token' => $includeTelegram ? '12345:unit-test-token' : '',
            'laravel-notifications.channels.telegram.chat_id' => $includeTelegram ? 'unit-test-chat' : '',
            'laravel-notifications.channels.telegram.api_base' => 'https://api.telegram.org',
            'javmeta_alerts.telegram.bot_token' => '',
            'javmeta_alerts.telegram.chat_id' => '',
            'javmeta_alerts.telegram.api_base' => 'https://api.telegram.org',
        ]);
        ClientBuilder::fake();
    }
}

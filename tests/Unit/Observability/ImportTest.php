<?php

declare(strict_types=1);

namespace Tests\Unit\Observability;

use JOOservices\Client\Client\ClientBuilder;
use JOOservices\Client\Testing\TestResponse;
use JOOservices\Client\Testing\TestResponseSequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Observability\ObservabilityImporter;
use RuntimeException;
use Tests\TestCase;

final class ImportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ClientBuilder::clearFake();

        parent::tearDown();
    }

    /** @return list<array{title: string, id: string}> every committed dashboard with the id the fake OpenObserve gives it */
    private function committedDashboards(): array
    {
        $legacy = ['JAVMETA Operations' => 'operations', 'JAVMETA Data Quality' => 'quality', 'JAVMETA Crawl debug' => 'crawl', 'JAVMETA Search parse' => 'search-parse'];
        $dashboards = [];
        foreach (glob(base_path('deploy/observability/dashboards/*.json')) ?: [] as $path) {
            $title = (string) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['title'];
            $dashboards[] = ['title' => $title, 'id' => ($legacy[$title] ?? basename($path, '.json')) . '-id'];
        }

        return $dashboards;
    }

    /** @return list<array{name: string, id: string}> every committed alert with the id the fake OpenObserve gives it */
    private function committedAlerts(): array
    {
        $legacy = [
            'javmeta_source_stale' => 'stale-id',
            'javmeta_api_error_rate_high' => 'error-rate-id',
            'javmeta_source_failure_rate' => 'failure-rate-id',
            'javmeta_queue_claimed_age_high' => 'claimed-age-id',
            'javmeta_dependency_down' => 'dependency-id',
            'javmeta_api_p95_high' => 'p95-id',
            'javmeta_postgres_connection_utilization_high' => 'pg-connections-id',
            'javmeta_postgres_connection_demand_warning' => 'pg-budget-warning-id',
            'javmeta_search_parse_degraded' => 'search-parse-alert-id',
            'javmeta_crawl_dispatch_warning' => 'dispatch-warning-id',
            'javmeta_crawl_dispatch_critical' => 'dispatch-critical-id',
        ];
        $alerts = [];
        foreach (glob(base_path('deploy/observability/alerts/*.json')) ?: [] as $path) {
            $name = (string) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['name'];
            $alerts[] = ['name' => $name, 'id' => $legacy[$name] ?? $name . '-id'];
        }

        return $alerts;
    }

    private function committedAlertCount(): int
    {
        return count($this->committedAlerts());
    }

    public function test_it_creates_then_updates_dashboards_alerts_and_telegram_destination_without_duplicates(): void
    {
        $this->configureImporter();

        $this->respond('GET', '/api/javmeta_it/alerts/templates', [
            [],
            [['name' => 'javmeta_telegram'], ['name' => 'javmeta_telegram_critical']],
        ]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [
            [],
            [['name' => 'javmeta_telegram', 'type' => 'http'], ['name' => 'javmeta_telegram_critical', 'type' => 'http']],
        ]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            ['dashboards' => []],
            ['dashboards' => array_map(static fn(array $d): array => ['dashboard_id' => $d['id'], 'title' => $d['title'], 'hash' => str_replace('-id', '-hash', $d['id']), 'folder_id' => 'default'], $this->committedDashboards())],
        ]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [
            ['list' => []],
            ['list' => array_map(static fn(array $a): array => ['alert_id' => $a['id'], 'name' => $a['name']], $this->committedAlerts())],
        ]);
        foreach ([
            ['PUT', '/api/javmeta_it/alerts/templates/javmeta_telegram'],
            ['PUT', '/api/javmeta_it/alerts/templates/javmeta_telegram_critical'],
            ['PUT', '/api/javmeta_it/alerts/destinations/javmeta_telegram'],
            ['PUT', '/api/javmeta_it/alerts/destinations/javmeta_telegram_critical'],
        ] as [$method, $path]) {
            $this->respond($method, $path, [[]]);
        }
        foreach ($this->committedDashboards() as $dashboard) {
            $this->respond('GET', '/api/javmeta_it/dashboards/' . $dashboard['id'], [['version' => 8, 'v8' => ['title' => $dashboard['title'], 'tabs' => []]]]);
            $this->respond('PUT', '/api/javmeta_it/dashboards/' . $dashboard['id'], [[]]);
        }
        foreach ($this->committedAlerts() as $alert) {
            $this->respond('GET', '/api/v2/javmeta_it/alerts/' . $alert['id'], [['alert_id' => $alert['id'], 'name' => $alert['name'], 'enabled' => false]]);
            $this->respond('PUT', '/api/v2/javmeta_it/alerts/' . $alert['id'], [[]]);
        }
        $this->respond('POST', '/api/javmeta_it/alerts/templates', [[], []]);
        $this->respond('POST', '/api/javmeta_it/alerts/destinations', [[], []]);
        $this->respond('POST', '/api/javmeta_it/dashboards', array_fill(0, count($this->committedDashboards()), []));
        $this->respond('POST', '/api/v2/javmeta_it/alerts', array_fill(0, $this->committedAlertCount(), []));

        $this->artisan('observability:import')
            ->expectsOutputToContain(sprintf('Imported %d dashboards and %d alerts', count($this->committedDashboards()), $this->committedAlertCount()))
            ->assertSuccessful();
        app(NotificationTemplateService::class)->save(
            'openobserve.telegram_warning',
            '[XCrawler][WARNING] {alert_name}',
            'Custom message for {stream_name}: {alert_agg_value} ({alert_operator} {alert_threshold})',
            true,
            'warning',
            null,
        );
        $this->artisan('observability:import')
            ->expectsOutputToContain(sprintf('Imported %d dashboards and %d alerts', count($this->committedDashboards()), $this->committedAlertCount()))
            ->assertSuccessful();

        $counts = [];
        foreach (ClientBuilder::recorded() as $record) {
            $key = $record->request->getMethod() . ' ' . $record->request->getUri()->getPath();
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        self::assertSame(2, $counts['POST /api/javmeta_it/alerts/templates']);
        self::assertSame(1, $counts['PUT /api/javmeta_it/alerts/templates/javmeta_telegram']);
        self::assertSame(1, $counts['PUT /api/javmeta_it/alerts/templates/javmeta_telegram_critical']);
        self::assertSame(2, $counts['POST /api/javmeta_it/alerts/destinations']);
        self::assertSame(1, $counts['PUT /api/javmeta_it/alerts/destinations/javmeta_telegram']);
        self::assertSame(1, $counts['PUT /api/javmeta_it/alerts/destinations/javmeta_telegram_critical']);
        self::assertSame(count($this->committedDashboards()), $counts['POST /api/javmeta_it/dashboards']);
        foreach ($this->committedDashboards() as $dashboard) {
            self::assertSame(1, $counts['PUT /api/javmeta_it/dashboards/' . $dashboard['id']]);
        }
        self::assertSame($this->committedAlertCount(), $counts['POST /api/v2/javmeta_it/alerts']);
        foreach ($this->committedAlerts() as $alert) {
            self::assertSame(1, $counts['PUT /api/v2/javmeta_it/alerts/' . $alert['id']]);
        }

        $dashboardUpdate = collect(ClientBuilder::recorded())->first(
            static fn($record): bool => $record->request->getMethod() === 'PUT'
                && $record->request->getUri()->getPath() === '/api/javmeta_it/dashboards/operations-id',
        );
        self::assertNotNull($dashboardUpdate);
        parse_str($dashboardUpdate->request->getUri()->getQuery(), $query);
        self::assertSame(['folder' => 'default', 'hash' => 'operations-hash'], $query);

        $destination = $this->requestBody('POST', '/api/javmeta_it/alerts/destinations');
        self::assertSame('javmeta_telegram', $destination['name']);
        self::assertSame('https://api.telegram.org/botunit-test-token/sendMessage', $destination['url']);
        self::assertSame('javmeta_telegram', $destination['template']);
        $criticalDestination = $this->requestBody('POST', '/api/javmeta_it/alerts/destinations', 'javmeta_telegram_critical');
        self::assertSame('javmeta_telegram_critical', $criticalDestination['template']);
        $expectedBody = "Stream: {stream_name}\n"
            . "Value: {alert_agg_value} ({alert_operator} {alert_threshold})\n"
            . "Time: {alert_trigger_time_str}\n"
            . '{alert_description}';
        $template = $this->requestBody('POST', '/api/javmeta_it/alerts/templates');
        $templateMessage = json_decode($template['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("[XCrawler][WARNING] {alert_name}\n" . $expectedBody, $templateMessage['text']);
        $criticalTemplate = $this->requestBody('POST', '/api/javmeta_it/alerts/templates', 'javmeta_telegram_critical');
        $criticalTemplateMessage = json_decode($criticalTemplate['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("[XCrawler][CRITICAL] {alert_name}\n" . $expectedBody, $criticalTemplateMessage['text']);
        $updatedTemplate = collect(ClientBuilder::recorded())->first(
            static fn($record): bool => $record->request->getMethod() === 'PUT'
                && $record->request->getUri()->getPath() === '/api/javmeta_it/alerts/templates/javmeta_telegram',
        );
        self::assertNotNull($updatedTemplate);
        $updatedMessage = json_decode((string) $updatedTemplate->request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            "[XCrawler][WARNING] {alert_name}\n"
            . 'Custom message for {stream_name}: {alert_agg_value} ({alert_operator} {alert_threshold})',
            json_decode($updatedMessage['body'], true, 512, JSON_THROW_ON_ERROR)['text'],
        );
        $criticalAlert = $this->requestBody('POST', '/api/v2/javmeta_it/alerts', 'javmeta_crawl_dispatch_critical');
        self::assertSame(['javmeta_telegram_critical'], $criticalAlert['destinations']);

        $dashboard = $this->requestBody('POST', '/api/javmeta_it/dashboards', 'JAVMETA Operations');
        self::assertSame('JAVMETA Operations', $dashboard['title']);
        $panels = collect($dashboard['tabs'][0]['panels'] ?? [])->keyBy('id');
        foreach ([
            'javmeta-crawl-queue',
            'javmeta-errors-by-source-and-code',
            'javmeta-source-freshness',
            'javmeta-crawl-rate-by-source',
        ] as $panelId) {
            self::assertTrue($panels->has($panelId), "Expected operations dashboard panel {$panelId}.");
        }

        self::assertSame('javmeta_crawl_queue_depth', $panels->get('javmeta-crawl-queue')['queries'][0]['fields']['stream']);
        self::assertSame('javmeta_source_last_success_age_seconds', $panels->get('javmeta-source-freshness')['queries'][0]['fields']['stream']);

        $errorQuery = $panels->get('javmeta-errors-by-source-and-code')['queries'][0];
        self::assertSame('javmeta_logs', $errorQuery['fields']['stream']);
        self::assertSame('logs', $errorQuery['fields']['stream_type']);
        self::assertStringContainsString('source_slug', $errorQuery['query']);
        self::assertStringContainsString('error_code', $errorQuery['query']);

        $rateQuery = $panels->get('javmeta-crawl-rate-by-source')['queries'][0];
        self::assertSame('javmeta_crawl_run_pages_fetched_1h', $rateQuery['fields']['stream']);
        self::assertStringContainsString('source_slug', $rateQuery['query']);

        $searchDashboard = $this->requestBody('POST', '/api/javmeta_it/dashboards', 'JAVMETA Search parse');
        $searchPanels = collect($searchDashboard['tabs'][0]['panels'] ?? [])->keyBy('id');
        foreach ([
            'search-parse-request-rate',
            'search-parse-cache-hit-ratio',
            'search-parse-p95-by-cache',
            'search-parse-backend-count',
            'search-parse-ollama-outcomes',
            'search-parse-ollama-p95',
            'search-parse-fallback-reasons',
        ] as $panelId) {
            self::assertTrue($searchPanels->has($panelId), "Expected search parse dashboard panel {$panelId}.");
            self::assertSame('javmeta_logs', $searchPanels->get($panelId)['queries'][0]['fields']['stream']);
            self::assertSame('logs', $searchPanels->get($panelId)['queries'][0]['fields']['stream_type']);
            self::assertStringContainsString("endpoint = '/api/v1/search/parse'", $searchPanels->get($panelId)['queries'][0]['query']);
        }

        $cacheRatioQuery = $searchPanels->get('search-parse-cache-hit-ratio')['queries'][0]['query'];
        self::assertStringContainsString("parse_cache_status = 'hit'", $cacheRatioQuery);
        self::assertStringContainsString('sum(CASE WHEN parse_cache_status', $cacheRatioQuery);
        $backendQuery = $searchPanels->get('search-parse-backend-count')['queries'][0]['query'];
        self::assertStringContainsString("parse_outcome = 'success'", $backendQuery);

        $searchAlert = $this->requestBody('POST', '/api/v2/javmeta_it/alerts', 'javmeta_search_parse_degraded');
        self::assertSame('logs', $searchAlert['stream_type']);
        self::assertSame('javmeta_logs', $searchAlert['stream_name']);
        self::assertStringContainsString('parse_duration_ms', $searchAlert['query_condition']['sql']);
        self::assertStringContainsString('HAVING count(*) >= 3', $searchAlert['query_condition']['sql']);
        self::assertStringNotContainsString('GROUP BY parse_cache_status', $searchAlert['query_condition']['sql']);
    }

    public function test_alerts_for_streams_that_do_not_exist_yet_are_reported_pending_and_strict_fails(): void
    {
        $this->configureImporter();
        $this->respond('GET', '/api/javmeta_it/alerts/templates', [
            [['name' => 'javmeta_telegram'], ['name' => 'javmeta_telegram_critical']],
            [['name' => 'javmeta_telegram'], ['name' => 'javmeta_telegram_critical']],
        ]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [
            [['name' => 'javmeta_telegram', 'type' => 'http'], ['name' => 'javmeta_telegram_critical', 'type' => 'http']],
            [['name' => 'javmeta_telegram', 'type' => 'http'], ['name' => 'javmeta_telegram_critical', 'type' => 'http']],
        ]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [['dashboards' => []], ['dashboards' => []]]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [['list' => []], ['list' => []]]);
        $this->respond('PUT', '/api/javmeta_it/alerts/templates/javmeta_telegram', [[], []]);
        $this->respond('PUT', '/api/javmeta_it/alerts/templates/javmeta_telegram_critical', [[], []]);
        $this->respond('PUT', '/api/javmeta_it/alerts/destinations/javmeta_telegram', [[], []]);
        $this->respond('PUT', '/api/javmeta_it/alerts/destinations/javmeta_telegram_critical', [[], []]);
        $this->respond('POST', '/api/javmeta_it/dashboards', array_fill(0, 2 * count($this->committedDashboards()), []));
        // Every alert creation answers 404 as OpenObserve does for a stream without data.
        $this->respond('POST', '/api/v2/javmeta_it/alerts', array_fill(0, 2 * $this->committedAlertCount(), ['code' => 404, 'message' => 'Stream not found']), 404);

        $this->artisan('observability:import')
            ->expectsOutputToContain('Alerts pending until their metric stream receives data')
            ->assertSuccessful();
        $this->artisan('observability:import', ['--strict' => true])
            ->expectsOutputToContain('javmeta_source_stale')
            ->assertFailed();
    }

    public function test_dry_run_does_not_contact_openobserve_or_require_credentials(): void
    {
        ClientBuilder::fake();

        $this->artisan('observability:import', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        self::assertSame([], ClientBuilder::recorded());
    }

    public function test_dashboards_sync_creates_then_updates_only_dashboards(): void
    {
        $this->configureImporter();
        $count = count($this->committedDashboards());
        $this->respond('GET', '/api/javmeta_it/dashboards', [
            ['dashboards' => []],
            ['dashboards' => array_map(static fn(array $d): array => ['dashboard_id' => $d['id'], 'title' => $d['title'], 'hash' => 'h', 'folder_id' => 'default'], $this->committedDashboards())],
        ]);
        $this->respond('POST', '/api/javmeta_it/dashboards', array_fill(0, $count, []));
        foreach ($this->committedDashboards() as $dashboard) {
            $this->respond('GET', '/api/javmeta_it/dashboards/' . $dashboard['id'], [['version' => 8, 'v8' => ['title' => $dashboard['title'], 'tabs' => []]]]);
            $this->respond('PUT', '/api/javmeta_it/dashboards/' . $dashboard['id'], [[]]);
        }

        $this->artisan('observability:dashboards:sync')->expectsOutputToContain(sprintf('Synced %d dashboards (created %d, updated 0)', $count, $count))->assertSuccessful();
        $this->artisan('observability:dashboards:sync')->expectsOutputToContain(sprintf('created 0, updated %d', $count))->assertSuccessful();

        foreach (ClientBuilder::recorded() as $record) {
            self::assertStringContainsString('/dashboards', $record->request->getUri()->getPath());
        }
    }

    public function test_dashboards_sync_dry_run_and_missing_configuration(): void
    {
        ClientBuilder::fake();
        $this->artisan('observability:dashboards:sync', ['--dry-run' => true])->expectsOutputToContain('Dry run: would upsert')->assertSuccessful();
        self::assertSame([], ClientBuilder::recorded());

        config()->set(['openobserve.url' => '', 'openobserve.password' => '']);
        $this->artisan('observability:dashboards:sync')->expectsOutputToContain('Missing required observability importer configuration')->assertFailed();
    }

    public function test_the_fleet_dashboards_exist_and_every_panel_reads_a_documented_stream(): void
    {
        $catalogue = (string) file_get_contents(base_path('docs/03-operations/telemetry.md'));
        preg_match_all('/`(javmeta_[a-z0-9_]+)`/', $catalogue, $matches);
        $documented = array_unique($matches[1]);
        $titles = [];
        foreach (glob(base_path('deploy/observability/dashboards/*.json')) ?: [] as $path) {
            $dashboard = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $titles[] = $dashboard['title'];
            $ids = [];
            foreach ($dashboard['tabs'][0]['panels'] as $panel) {
                self::assertNotContains($panel['id'], $ids, basename($path) . ' repeats a panel id');
                $ids[] = $panel['id'];
                $field = $panel['queries'][0]['fields'];
                if ($field['stream_type'] === 'metrics') {
                    self::assertContains($field['stream'], $documented, basename($path) . ' ' . $panel['id']);
                    self::assertStringContainsString('"' . $field['stream'] . '"', $panel['queries'][0]['query'], basename($path) . ' ' . $panel['id']);
                }
            }
        }
        foreach (['JAVMETA Fleet overview', 'JAVMETA Crawl throughput and quality', 'JAVMETA Queues and workers', 'JAVMETA Browser services', 'JAVMETA Data growth', 'JAVMETA Identity merges'] as $title) {
            self::assertContains($title, $titles);
        }
    }

    public function test_every_alert_sql_uses_a_configured_telemetry_stream(): void
    {
        $catalogue = file_get_contents(base_path('docs/03-operations/telemetry.md'));
        self::assertIsString($catalogue);
        preg_match_all('/^\|\s*`(javmeta_[a-z0-9_]+)`\s*\|/m', $catalogue, $matches);
        $streams = $matches[1];
        self::assertNotEmpty($streams);

        foreach (glob(base_path('deploy/observability/alerts/*.json')) ?: [] as $path) {
            $alert = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $sql = $alert['query_condition']['sql'] ?? '';
            self::assertSame('sql', $alert['query_condition']['type'] ?? null, basename($path));
            self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $sql, basename($path));
            self::assertMatchesRegularExpression('/\bFROM\s+"([a-z0-9_]+)"/i', $sql, basename($path));
            preg_match('/\bFROM\s+"([a-z0-9_]+)"/i', $sql, $from);
            if (($alert['stream_type'] ?? null) === 'logs') {
                self::assertSame('javmeta_logs', $from[1], basename($path));
            } else {
                self::assertContains($from[1], $streams, basename($path));
            }
            self::assertSame($from[1], $alert['stream_name'] ?? null, basename($path));
        }
    }

    /**
     * The PostgreSQL capacity alert reads the newest sample and holds for five full minutes.
     */
    public function test_postgres_utilization_alert_uses_current_sample_and_five_minute_hold(): void
    {
        $alert = json_decode(
            (string) file_get_contents(base_path('deploy/observability/alerts/javmeta_postgres_connection_utilization_high.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $sql = $alert['query_condition']['sql'] ?? '';

        self::assertStringContainsString('FROM (SELECT _timestamp, value FROM "javmeta_postgres_connection_utilization"', $sql);
        self::assertStringContainsString('ORDER BY _timestamp DESC LIMIT 1) AS latest WHERE value >= 0.85', $sql);
        self::assertSame(300, $alert['pending_period_sec'] ?? null);
        self::assertSame(1, $alert['trigger_condition']['frequency'] ?? null);
        self::assertSame(5, $alert['trigger_condition']['period'] ?? null);
    }

    public function test_crawl_dispatch_alerts_only_consider_the_latest_sample_from_the_evaluation_period(): void
    {
        foreach (['warning', 'critical'] as $severity) {
            $alert = json_decode(
                (string) file_get_contents(base_path("deploy/observability/alerts/javmeta_crawl_dispatch_{$severity}.json")),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            $sql = $alert['query_condition']['sql'] ?? '';

            self::assertStringContainsString("severity = '{$severity}'", $sql);
            self::assertStringContainsString("_timestamp >= now() - INTERVAL '5 minutes'", $sql);
            self::assertStringContainsString('ORDER BY _timestamp DESC LIMIT 1) AS latest WHERE value > 0', $sql);
        }
    }

    public function test_it_fails_before_writing_when_telegram_credentials_are_missing(): void
    {
        $this->configureImporter();
        config()->set([
            'laravel-notifications.channels.telegram.bot_token' => '',
            'laravel-notifications.channels.telegram.chat_id' => '',
            'javmeta_alerts.telegram.bot_token' => '',
            'javmeta_alerts.telegram.chat_id' => '',
        ]);
        ClientBuilder::fake();

        $this->artisan('observability:import')->assertExitCode(1);

        self::assertSame([], ClientBuilder::recorded());
    }

    public function test_it_fails_without_exposing_response_body_when_openobserve_rejects_a_request(): void
    {
        $this->configureImporter();
        $this->respond('GET', '/api/javmeta_it/alerts/templates', [['message' => 'authorization rejected']], 401);

        $this->artisan('observability:import')
            ->expectsOutputToContain('HTTP 401')
            ->assertExitCode(1);

        self::assertCount(1, ClientBuilder::recorded());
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

    /** @return array<string, mixed> */
    private function requestBody(string $method, string $path, ?string $title = null): array
    {
        foreach (ClientBuilder::recorded() as $record) {
            if ($record->request->getMethod() === $method && $record->request->getUri()->getPath() === $path) {
                $body = json_decode((string) $record->request->getBody(), true, 512, JSON_THROW_ON_ERROR);
                if ($title === null || ($body['title'] ?? null) === $title || ($body['name'] ?? null) === $title) {
                    return $body;
                }
            }
        }

        self::fail("No recorded request matched {$method} {$path} with title " . ($title ?? '(any)') . '.');
    }

    private function configureImporter(): void
    {
        config()->set([
            'openobserve.url' => 'https://openobserve.test',
            'openobserve.org' => 'javmeta_it',
            'openobserve.email' => 'unit@example.test',
            'openobserve.password' => 'unit-test-password',
            'openobserve.timeout' => 1,
            'laravel-notifications.channels.telegram.bot_token' => 'unit-test-token',
            'laravel-notifications.channels.telegram.chat_id' => 'unit-test-chat',
            'laravel-notifications.channels.telegram.api_base' => 'https://api.telegram.org',
            'javmeta_alerts.telegram.bot_token' => '',
            'javmeta_alerts.telegram.chat_id' => '',
            'javmeta_alerts.telegram.api_base' => 'https://api.telegram.org',
        ]);
        ClientBuilder::fake();
    }

    public function test_openobserve_telegram_payloads_keep_single_brace_supported_placeholders_without_double_braces(): void
    {
        $this->configureImporter();
        $this->respond('GET', '/api/javmeta_it/alerts/templates', [[]]);
        $this->respond('GET', '/api/javmeta_it/alerts/destinations', [[]]);
        $this->respond('GET', '/api/javmeta_it/dashboards', [['dashboards' => []]]);
        $this->respond('GET', '/api/v2/javmeta_it/alerts', [['list' => []]]);
        $this->respond('POST', '/api/javmeta_it/alerts/templates', [[], []]);
        $this->respond('POST', '/api/javmeta_it/alerts/destinations', [[], []]);
        $this->respond('POST', '/api/javmeta_it/dashboards', array_fill(0, count($this->committedDashboards()), []));
        $this->respond('POST', '/api/v2/javmeta_it/alerts', array_fill(0, $this->committedAlertCount(), []));

        $this->artisan('observability:import')->assertSuccessful();

        $expectedBody = "Stream: {stream_name}\n"
            . "Value: {alert_agg_value} ({alert_operator} {alert_threshold})\n"
            . "Time: {alert_trigger_time_str}\n"
            . '{alert_description}';

        $warningTemplate = $this->requestBody('POST', '/api/javmeta_it/alerts/templates', 'javmeta_telegram');
        $warningPayload = json_decode($warningTemplate['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('{{', $warningPayload['text']);
        self::assertStringNotContainsString('}}', $warningPayload['text']);
        self::assertSame("[XCrawler][WARNING] {alert_name}\n" . $expectedBody, $warningPayload['text']);

        $criticalTemplate = $this->requestBody('POST', '/api/javmeta_it/alerts/templates', 'javmeta_telegram_critical');
        $criticalPayload = json_decode($criticalTemplate['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('{{', $criticalPayload['text']);
        self::assertStringNotContainsString('}}', $criticalPayload['text']);
        self::assertSame("[XCrawler][CRITICAL] {alert_name}\n" . $expectedBody, $criticalPayload['text']);

        foreach ([$warningPayload['text'], $criticalPayload['text']] as $text) {
            preg_match_all('/\{([^{}]+)\}/', $text, $matches);
            self::assertNotEmpty($matches[1]);
            foreach ($matches[1] as $placeholder) {
                self::assertContains($placeholder, ObservabilityImporter::SUPPORTED_TEMPLATE_PLACEHOLDERS);
            }
        }
    }

    public function test_building_a_telegram_template_rejects_unsupported_double_brace_and_malformed_placeholders(): void
    {
        $importer = new ObservabilityImporter();

        self::assertSame(
            [
                'alert_level',
                'alert_name',
                'alert_status',
                'stream_name',
                'alert_description',
                'alert_operator',
                'alert_threshold',
                'alert_agg_value',
                'alert_trigger_time_str',
            ],
            ObservabilityImporter::SUPPORTED_TEMPLATE_PLACEHOLDERS,
        );

        $cases = [
            'unknown single-brace placeholder' => [
                "[XCrawler][WARNING] {alert_name}\nTriggered for {stream_name}. {rows}",
                'rows',
            ],
            'another unknown single-brace placeholder' => [
                "[XCrawler][WARNING] {alert_name}\nCustom {source_slug}",
                'source_slug',
            ],
            'Go-style double-brace placeholder' => [
                "[XCrawler][WARNING] {{.alert_name}}\nStream: {stream_name}",
                '{{.alert_name}}',
            ],
            'double-brace placeholder without dot' => [
                "[XCrawler][WARNING] {{alert_name}}\nStream: {stream_name}",
                '{{alert_name}}',
            ],
            'unclosed brace' => [
                "[XCrawler][WARNING] {alert_name}\nBroken {stream_name",
                'braces',
            ],
            'empty braces' => [
                "[XCrawler][WARNING] {alert_name}\nBroken {}",
                'braces',
            ],
        ];

        foreach ($cases as $label => [$text, $expectedMessageFragment]) {
            try {
                $importer->buildTelegramTemplate('javmeta_telegram', 'WARNING', 'unit-test-chat', $text);
                self::fail("Expected RuntimeException for {$label}.");
            } catch (RuntimeException $error) {
                self::assertStringContainsString($expectedMessageFragment, $error->getMessage(), $label);
            }
        }
    }
}

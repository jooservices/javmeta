<?php

declare(strict_types=1);

namespace App\Services\Observability;

use App\Services\Notifications\NotificationRenderer;
use JOOservices\Client\Client\ClientBuilder;
use JOOservices\Client\Client\HttpClient;
use JOOservices\Client\Response\Response;
use RuntimeException;
use Throwable;

final class ObservabilityImporter
{
    /**
     * Single-brace placeholders OpenObserve substitutes, from OpenObserve's own o2_default_content template.
     *
     * @var list<string>
     */
    public const SUPPORTED_TEMPLATE_PLACEHOLDERS = [
        'alert_level',
        'alert_name',
        'alert_status',
        'stream_name',
        'alert_description',
        'alert_operator',
        'alert_threshold',
        'alert_agg_value',
        'alert_trigger_time_str',
    ];

    private const TELEGRAM_TEMPLATE_NAME = ObservabilityVerifier::DEFAULT_DESTINATION;

    private const TELEGRAM_CRITICAL_TEMPLATE_NAME = 'javmeta_telegram_critical';

    private ?HttpClient $client = null;

    private readonly ObservabilityComparator $comparator;

    private readonly ObservabilityVerifier $verifier;

    public function __construct(
        private readonly ?NotificationRenderer $notificationRenderer = null,
        ?ObservabilityComparator $comparator = null,
        ?ObservabilityVerifier $verifier = null,
    ) {
        $this->comparator = $comparator ?? new ObservabilityComparator();
        $this->verifier = $verifier ?? new ObservabilityVerifier($this->comparator, self::TELEGRAM_TEMPLATE_NAME);
    }

    /**
     * Import or update managed dashboards, alert definitions, and the Telegram destinations.
     *
     * @return array<string, mixed>
     */
    public function import(bool $dryRun = false): array
    {
        $dashboardEntries = $this->loadDefinitionsWithFiles('dashboards');
        $alertEntries = $this->loadDefinitionsWithFiles('alerts');
        $dashboards = array_column($dashboardEntries, 'definition');
        $alerts = array_column($alertEntries, 'definition');
        $this->validateDefinitions($dashboards, $alerts);

        if ($dryRun) {
            return $this->dryRunPlan($dashboardEntries, $alertEntries);
        }

        $telegram = $this->telegramConfiguration();
        $this->assertConfiguration($telegram);

        $desiredTemplates = [
            $this->telegramTemplate(self::TELEGRAM_TEMPLATE_NAME, 'WARNING', $telegram['chat_id']),
            $this->telegramTemplate(self::TELEGRAM_CRITICAL_TEMPLATE_NAME, 'CRITICAL', $telegram['chat_id']),
        ];
        $desiredDestinations = [
            $this->telegramDestination($telegram, self::TELEGRAM_TEMPLATE_NAME, self::TELEGRAM_TEMPLATE_NAME),
            $this->telegramDestination(
                $telegram,
                self::TELEGRAM_CRITICAL_TEMPLATE_NAME,
                self::TELEGRAM_CRITICAL_TEMPLATE_NAME,
            ),
        ];

        $templates = $this->resources($this->path('/alerts/templates'));
        $destinations = $this->resources($this->path('/alerts/destinations'));
        $dashboardResources = $this->resources($this->path('/dashboards'), 'dashboards');
        $alertResources = $this->resources($this->alertsPath(), 'list');

        $result = $this->emptyImportResult(count($dashboards), count($alerts));
        $this->syncTemplates($desiredTemplates, $templates, $result);
        $this->syncDestinations($desiredDestinations, $destinations, $result);
        $this->syncDashboardList($dashboards, $dashboardResources, $result);
        $this->syncAlertList($alerts, $alertResources, $result);
        $result['changed'] = $this->hasChanges($result);

        return $result;
    }

    /**
     * Compare the live OpenObserve installation against committed alert and dashboard definitions.
     *
     * @return array{
     *     ok: bool,
     *     dashboards_expected: int,
     *     alerts_expected: int,
     *     missing_dashboards: list<string>,
     *     missing_rules: list<string>,
     *     disabled_rules: list<string>,
     *     unrouted_rules: list<array{rule: string, reason: string}>,
     *     placeholder_destinations: list<array{destination: string, reason: string}>
     * }
     */
    public function verify(): array
    {
        $dashboards = $this->loadDefinitions('dashboards');
        $alerts = $this->loadDefinitions('alerts');
        $this->validateDefinitions($dashboards, $alerts);
        $this->assertOpenObserveConfiguration();

        $templates = $this->resources($this->path('/alerts/templates'));
        $destinations = $this->resources($this->path('/alerts/destinations'));
        $dashboardResources = $this->resources($this->path('/dashboards'), 'dashboards');
        $alertResources = $this->hydrateAlertsForVerify(
            $this->resources($this->alertsPath(), 'list'),
            array_column($alerts, 'name'),
        );

        return $this->verifier->verify(
            $dashboards,
            $alerts,
            $dashboardResources,
            $alertResources,
            $destinations,
            $templates,
        );
    }

    /**
     * Import or update the managed dashboards only: no alerts, templates or destinations are touched, so it needs
     * the OpenObserve connection but no Telegram settings.
     *
     * @return array{dry_run: bool, dashboards: int, created: int, updated: int, unchanged: int}
     */
    public function syncDashboards(bool $dryRun = false): array
    {
        $dashboards = $this->loadDefinitions('dashboards');
        $this->validateDefinitions($dashboards, []);
        $result = [
            'dry_run' => $dryRun,
            'dashboards' => count($dashboards),
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
        ];
        if ($dryRun) {
            return $result;
        }

        $this->assertOpenObserveConfiguration();

        $existing = $this->resources($this->path('/dashboards'), 'dashboards');
        foreach ($dashboards as $dashboard) {
            $status = $this->upsertDashboard($dashboard, $existing);
            $result[$status]++;
        }

        return $result;
    }

    /**
     * @param  list<array{file: string, definition: array<string, mixed>}>  $dashboardEntries
     * @param  list<array{file: string, definition: array<string, mixed>}>  $alertEntries
     * @return array<string, mixed>
     */
    private function dryRunPlan(array $dashboardEntries, array $alertEntries): array
    {
        $apiBase = $this->telegramApiBase();
        $redactedUrl = rtrim($apiBase, '/') . '/bot<redacted>/sendMessage';

        return [
            'dry_run' => true,
            'dashboards' => count($dashboardEntries),
            'alerts' => count($alertEntries),
            'plan' => [
                'templates' => [
                    ['name' => self::TELEGRAM_TEMPLATE_NAME, 'severity' => 'WARNING'],
                    ['name' => self::TELEGRAM_CRITICAL_TEMPLATE_NAME, 'severity' => 'CRITICAL'],
                ],
                'destinations' => [
                    [
                        'name' => self::TELEGRAM_TEMPLATE_NAME,
                        'template' => self::TELEGRAM_TEMPLATE_NAME,
                        'url' => $redactedUrl,
                    ],
                    [
                        'name' => self::TELEGRAM_CRITICAL_TEMPLATE_NAME,
                        'template' => self::TELEGRAM_CRITICAL_TEMPLATE_NAME,
                        'url' => $redactedUrl,
                    ],
                ],
                'dashboards' => array_map(
                    static fn(array $entry): array => [
                        'title' => (string) $entry['definition']['title'],
                        'file' => $entry['file'],
                    ],
                    $dashboardEntries,
                ),
                'alerts' => array_map(
                    static fn(array $entry): array => [
                        'name' => (string) $entry['definition']['name'],
                        'file' => $entry['file'],
                        'stream_type' => (string) ($entry['definition']['stream_type'] ?? 'metrics'),
                        'stream_name' => (string) $entry['definition']['stream_name'],
                        'destinations' => $entry['definition']['destinations'] ?? [self::TELEGRAM_TEMPLATE_NAME],
                        'enabled' => (bool) ($entry['definition']['enabled'] ?? true),
                    ],
                    $alertEntries,
                ),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function emptyImportResult(int $dashboardCount, int $alertCount): array
    {
        return [
            'dry_run' => false,
            'changed' => false,
            'dashboards' => $dashboardCount,
            'alerts' => $alertCount,
            'template_created' => false,
            'destination_created' => false,
            'templates_created' => 0,
            'templates_updated' => 0,
            'templates_unchanged' => 0,
            'destinations_created' => 0,
            'destinations_updated' => 0,
            'destinations_unchanged' => 0,
            'dashboards_created' => 0,
            'dashboards_updated' => 0,
            'dashboards_unchanged' => 0,
            'alerts_created' => 0,
            'alerts_updated' => 0,
            'alerts_unchanged' => 0,
            'alerts_pending' => [],
        ];
    }

    /** @param array<string, mixed> $result */
    private function hasChanges(array $result): bool
    {
        return ($result['templates_created'] + $result['templates_updated']
            + $result['destinations_created'] + $result['destinations_updated']
            + $result['dashboards_created'] + $result['dashboards_updated']
            + $result['alerts_created'] + $result['alerts_updated']) > 0;
    }

    /**
     * @param  list<array<string, mixed>>  $desiredTemplates
     * @param  list<array<string, mixed>>  $existing
     * @param  array<string, mixed>  $result
     */
    private function syncTemplates(array $desiredTemplates, array $existing, array &$result): void
    {
        foreach ($desiredTemplates as $template) {
            $status = $this->upsertNamed(
                $this->path('/alerts/templates'),
                $template,
                $existing,
                fn(array $desired, array $current): bool => $this->comparator->templateMatches($desired, $current),
            );
            $result['templates_' . $status]++;
            if (($template['name'] ?? null) === self::TELEGRAM_TEMPLATE_NAME) {
                $result['template_created'] = $status === 'created';
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $desiredDestinations
     * @param  list<array<string, mixed>>  $existing
     * @param  array<string, mixed>  $result
     */
    private function syncDestinations(array $desiredDestinations, array $existing, array &$result): void
    {
        foreach ($desiredDestinations as $destination) {
            $status = $this->upsertNamed(
                $this->path('/alerts/destinations'),
                $destination,
                $existing,
                fn(array $desired, array $current): bool => $this->comparator->destinationMatches($desired, $current),
            );
            $result['destinations_' . $status]++;
            if (($destination['name'] ?? null) === self::TELEGRAM_TEMPLATE_NAME) {
                $result['destination_created'] = $status === 'created';
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $dashboards
     * @param  list<array<string, mixed>>  $existing
     * @param  array<string, mixed>  $result
     */
    private function syncDashboardList(array $dashboards, array $existing, array &$result): void
    {
        foreach ($dashboards as $dashboard) {
            $status = $this->upsertDashboard($dashboard, $existing);
            $result['dashboards_' . $status]++;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @param  list<array<string, mixed>>  $existing
     * @param  array<string, mixed>  $result
     */
    private function syncAlertList(array $alerts, array $existing, array &$result): void
    {
        foreach ($alerts as $alert) {
            $alert['destinations'] ??= [self::TELEGRAM_TEMPLATE_NAME];
            try {
                $status = $this->upsertAlert($alert, $existing);
                $result['alerts_' . $status]++;
            } catch (StreamNotReady) {
                // OpenObserve only accepts an alert for a stream that already received data.
                // Report it so a rerun after the first metrics publish completes the import.
                $result['alerts_pending'][] = (string) $alert['name'];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $alerts
     * @param  list<mixed>  $expectedNames
     * @return list<array<string, mixed>>
     */
    private function hydrateAlertsForVerify(array $alerts, array $expectedNames): array
    {
        $expected = [];
        foreach ($expectedNames as $name) {
            if (is_string($name) && $name !== '') {
                $expected[$name] = true;
            }
        }

        $hydrated = [];
        foreach ($alerts as $alert) {
            $name = $alert['name'] ?? null;
            $needsDetail = is_string($name)
                && isset($expected[$name])
                && (! array_key_exists('enabled', $alert) || ! array_key_exists('destinations', $alert));
            $id = $alert['id'] ?? $alert['alert_id'] ?? null;
            if ($needsDetail && is_string($id) && $id !== '') {
                $hydrated[] = $this->request('GET', $this->alertsPath() . '/' . rawurlencode($id));

                continue;
            }
            $hydrated[] = $alert;
        }

        return $hydrated;
    }

    /** @return list<array<string, mixed>> */
    private function loadDefinitions(string $kind): array
    {
        return array_column($this->loadDefinitionsWithFiles($kind), 'definition');
    }

    /** @return list<array{file: string, definition: array<string, mixed>}> */
    private function loadDefinitionsWithFiles(string $kind): array
    {
        $paths = glob(base_path("deploy/observability/{$kind}/*.json")) ?: [];
        sort($paths, SORT_STRING);

        if ($paths === []) {
            throw new RuntimeException("No observability {$kind} definitions were found.");
        }

        $definitions = [];
        foreach ($paths as $path) {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || array_is_list($decoded)) {
                throw new RuntimeException('Observability definition must be a JSON object: ' . basename($path));
            }
            $definitions[] = [
                'file' => basename($path),
                'definition' => $decoded,
            ];
        }

        return $definitions;
    }

    /** @param list<array<string, mixed>> $dashboards
     *  @param list<array<string, mixed>> $alerts
     */
    private function validateDefinitions(array $dashboards, array $alerts): void
    {
        $this->validateDashboardDefinitions($dashboards);
        $this->validateAlertDefinitions($alerts);
    }

    /** @param list<array<string, mixed>> $dashboards */
    private function validateDashboardDefinitions(array $dashboards): void
    {
        $titles = [];
        foreach ($dashboards as $dashboard) {
            $title = $dashboard['title'] ?? null;
            if (! is_string($title) || $title === '') {
                throw new RuntimeException('Each dashboard definition requires a title.');
            }
            if (isset($titles[$title])) {
                throw new RuntimeException('Dashboard titles must be unique: ' . $title);
            }
            $titles[$title] = true;
        }
    }

    /** @param list<array<string, mixed>> $alerts */
    private function validateAlertDefinitions(array $alerts): void
    {
        $names = [];
        foreach ($alerts as $alert) {
            $name = $alert['name'] ?? null;
            $streamName = $alert['stream_name'] ?? null;
            $sql = $alert['query_condition']['sql'] ?? null;
            if (
                ! is_string($name) || $name === ''
                || ! is_string($streamName) || $streamName === ''
                || ! is_string($sql) || $sql === ''
            ) {
                throw new RuntimeException('Each alert definition requires a name, stream_name, and SQL query.');
            }
            if (isset($names[$name])) {
                throw new RuntimeException('Alert names must be unique: ' . $name);
            }
            $this->validateAlertDestinations($alert['destinations'] ?? [self::TELEGRAM_TEMPLATE_NAME]);
            $names[$name] = true;
        }
    }

    private function validateAlertDestinations(mixed $destinations): void
    {
        if (! is_array($destinations) || ! array_is_list($destinations) || $destinations === []) {
            throw new RuntimeException('Alert destinations must be a non-empty list when configured.');
        }

        foreach ($destinations as $destinationName) {
            if (! is_string($destinationName) || $destinationName === '') {
                throw new RuntimeException('Alert destination names must be non-empty strings.');
            }
        }
    }

    /** @return array{bot_token: string, chat_id: string, api_base: string} */
    private function telegramConfiguration(): array
    {
        $botToken = $this->firstStringConfig([
            'laravel-notifications.channels.telegram.bot_token',
            'javmeta_alerts.telegram.bot_token',
        ]);
        $chatId = $this->firstStringConfig([
            'laravel-notifications.channels.telegram.chat_id',
            'javmeta_alerts.telegram.chat_id',
        ]);

        return [
            'bot_token' => $botToken,
            'chat_id' => $chatId,
            'api_base' => $this->telegramApiBase(),
        ];
    }

    private function telegramApiBase(): string
    {
        return $this->firstStringConfig([
            'laravel-notifications.channels.telegram.api_base',
            'javmeta_alerts.telegram.api_base',
        ]) ?: 'https://api.telegram.org';
    }

    /** @param list<string> $keys */
    private function firstStringConfig(array $keys): string
    {
        foreach ($keys as $key) {
            $value = config($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    private function assertOpenObserveConfiguration(): void
    {
        $missing = [];
        foreach (['openobserve.url', 'openobserve.org', 'openobserve.email', 'openobserve.password'] as $name) {
            $value = config($name);
            if (! is_string($value) || trim($value) === '') {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing required observability importer configuration: ' . implode(', ', $missing) . '.',
            );
        }
    }

    /** @param array{bot_token: string, chat_id: string, api_base: string} $telegram */
    private function assertConfiguration(array $telegram): void
    {
        $required = [
            'openobserve.url' => config('openobserve.url'),
            'openobserve.org' => config('openobserve.org'),
            'openobserve.email' => config('openobserve.email'),
            'openobserve.password' => config('openobserve.password'),
            'NOTIFICATION_TELEGRAM_BOT_TOKEN' => $telegram['bot_token'],
            'NOTIFICATION_TELEGRAM_CHAT_ID' => $telegram['chat_id'],
        ];
        $missing = [];
        foreach ($required as $name => $value) {
            if (! is_string($value) || trim($value) === '') {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing required observability importer configuration: ' . implode(', ', $missing) . '.',
            );
        }
    }

    /** @return array<string, mixed> */
    public function buildTelegramTemplate(string $name, string $severity, string $chatId, string $text): array
    {
        $this->assertSupportedTemplatePlaceholders($text);

        return [
            'name' => $name,
            'title' => 'JAVMETA Telegram ' . strtolower($severity) . ' alert',
            'type' => 'http',
            'body' => json_encode([
                'chat_id' => $chatId,
                'text' => $text,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /** @return array<string, mixed> */
    private function telegramTemplate(string $name, string $severity, string $chatId): array
    {
        $key = $severity === 'CRITICAL' ? 'openobserve.telegram_critical' : 'openobserve.telegram_warning';
        $templates = ($this->notificationRenderer ?? app(NotificationRenderer::class))->templates($key);
        $text = $templates['title_template'] . "\n" . $templates['body_template'];

        return $this->buildTelegramTemplate($name, $severity, $chatId, $text);
    }

    private function assertSupportedTemplatePlaceholders(string $text): void
    {
        if (preg_match('/\{\{([^{}]+)\}\}/', $text, $doubleMatch) === 1) {
            throw new RuntimeException(
                sprintf('Unsupported OpenObserve template placeholder: %s.', $doubleMatch[0]),
            );
        }

        preg_match_all('/\{([^{}]+)\}/', $text, $matches);
        $remaining = (string) preg_replace('/\{[^{}]+\}/', '', $text);
        if (preg_match('/[{}]/', $remaining) === 1) {
            throw new RuntimeException(
                'Unsupported OpenObserve template placeholder syntax: braces must wrap a single placeholder name.',
            );
        }

        foreach ($matches[1] as $placeholder) {
            if (! in_array($placeholder, self::SUPPORTED_TEMPLATE_PLACEHOLDERS, true)) {
                throw new RuntimeException(
                    sprintf('Unsupported OpenObserve template placeholder: {%s}.', $placeholder),
                );
            }
        }
    }

    /** @param array{bot_token: string, chat_id: string, api_base: string} $telegram
     *  @return array<string, mixed>
     */
    private function telegramDestination(array $telegram, string $name, string $template): array
    {
        return [
            'name' => $name,
            'url' => rtrim($telegram['api_base'], '/') . '/bot' . $telegram['bot_token'] . '/sendMessage',
            'method' => 'post',
            'type' => 'http',
            'template' => $template,
            'skip_tls_verify' => false,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function resources(string $path, string $listKey = ''): array
    {
        $payload = $this->request('GET', $path);
        if (array_is_list($payload)) {
            return array_values(array_filter($payload, 'is_array'));
        }

        if ($listKey !== '' && isset($payload[$listKey]) && is_array($payload[$listKey])) {
            return array_values(array_filter($payload[$listKey], 'is_array'));
        }

        foreach (['list', 'data', 'items'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key]) && array_is_list($payload[$key])) {
                return array_values(array_filter($payload[$key], 'is_array'));
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  list<array<string, mixed>>  $existing
     * @param  callable(array<string, mixed>, array<string, mixed>): bool  $matches
     * @return 'created'|'updated'|'unchanged'
     */
    private function upsertNamed(string $collectionPath, array $definition, array $existing, callable $matches): string
    {
        $name = (string) $definition['name'];
        $match = $this->matchByName($existing, $name);
        if ($match === null) {
            $this->request('POST', $collectionPath, $definition);

            return 'created';
        }

        if ($matches($definition, $match)) {
            return 'unchanged';
        }

        $this->request('PUT', $collectionPath . '/' . rawurlencode($name), $definition);

        return 'updated';
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  list<array<string, mixed>>  $existing
     * @return 'created'|'updated'|'unchanged'
     */
    private function upsertDashboard(array $definition, array $existing): string
    {
        $match = $this->matchDashboardByTitle($existing, (string) $definition['title']);
        if ($match === null) {
            $this->request('POST', $this->path('/dashboards'), $definition);

            return 'created';
        }

        $id = $match['dashboard_id'] ?? $match['dashboardId'] ?? $match['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('OpenObserve returned a dashboard without an id.');
        }

        $hash = $match['hash'] ?? null;
        $folder = $match['folder_id'] ?? null;
        if (! is_string($hash) || $hash === '' || ! is_string($folder) || $folder === '') {
            throw new RuntimeException('OpenObserve returned a dashboard without its hash or folder id.');
        }

        $current = $this->dashboardDetail($match, $id, $folder);
        if ($this->comparator->dashboardMatches($definition, $current)) {
            return 'unchanged';
        }

        $path = $this->path('/dashboards/' . rawurlencode($id));
        $body = $definition;
        $body['dashboardId'] = $id;
        $this->request('PUT', $path, $body, ['folder' => $folder, 'hash' => $hash]);

        return 'updated';
    }

    /**
     * @param  array<string, mixed>  $match
     * @return array<string, mixed>
     */
    private function dashboardDetail(array $match, string $id, string $folder): array
    {
        $version = $match['version'] ?? null;
        if (is_array($match['tabs'] ?? null) || (is_int($version) && is_array($match['v' . $version] ?? null))) {
            return $match;
        }

        /** @var array<string, mixed> $detail */
        $detail = $this->request('GET', $this->path('/dashboards/' . rawurlencode($id)), [], ['folder' => $folder]);

        return $detail;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  list<array<string, mixed>>  $existing
     * @return 'created'|'updated'|'unchanged'
     */
    private function upsertAlert(array $definition, array $existing): string
    {
        $match = $this->matchByName($existing, (string) $definition['name']);
        if ($match === null) {
            try {
                $this->request('POST', $this->alertsPath(), $definition);
            } catch (RuntimeException $error) {
                if (str_contains($error->getMessage(), 'returned HTTP 404')) {
                    throw new StreamNotReady((string) $definition['stream_name'], previous: $error);
                }

                throw $error;
            }

            return 'created';
        }

        $id = $match['id'] ?? $match['alert_id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('OpenObserve returned an alert without an id.');
        }

        $current = $this->alertDetail($match, $id);
        if ($this->comparator->alertMatches($definition, $current)) {
            return 'unchanged';
        }

        $definition['id'] = $id;
        $this->request('PUT', $this->alertsPath() . '/' . rawurlencode($id), $definition);

        return 'updated';
    }

    /**
     * @param  array<string, mixed>  $match
     * @return array<string, mixed>
     */
    private function alertDetail(array $match, string $id): array
    {
        if (
            array_key_exists('query_condition', $match)
            && array_key_exists('trigger_condition', $match)
            && array_key_exists('destinations', $match)
            && array_key_exists('enabled', $match)
        ) {
            return $match;
        }

        /** @var array<string, mixed> $detail */
        $detail = $this->request('GET', $this->alertsPath() . '/' . rawurlencode($id));

        return $detail;
    }

    /**
     * @param  list<array<string, mixed>>  $dashboards
     * @return array<string, mixed>|null
     */
    private function matchDashboardByTitle(array $dashboards, string $title): ?array
    {
        foreach ($dashboards as $resource) {
            if (($resource['title'] ?? null) === $title) {
                return $resource;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $resources
     *  @return array<string, mixed>|null
     */
    private function matchByName(array $resources, string $name): ?array
    {
        foreach ($resources as $resource) {
            if (($resource['name'] ?? null) === $name) {
                return $resource;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $body
     *  @param array<string, scalar|array<array-key, scalar>|null> $query
     *  @return array<array-key, mixed>
     */
    private function request(string $method, string $path, array $body = [], array $query = []): array
    {
        $builder = $this->client()->requestBuilder()
            ->method($method, $path)
            ->withHeader('Accept', 'application/json');
        if ($query !== []) {
            $builder = $builder->withQuery($query);
        }
        if ($body !== []) {
            $builder = $builder->withJson($body);
        }

        $prepared = $builder->build();
        try {
            $response = Response::from($this->client()->send($prepared->toPsr(), $prepared->options()));
        } catch (Throwable $error) {
            throw new RuntimeException("OpenObserve API request failed ({$method} {$path}).", previous: $error);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "OpenObserve API request returned HTTP {$response->status()} ({$method} {$path}).",
            );
        }

        if (trim($response->body()) === '') {
            return [];
        }

        try {
            return $response->json();
        } catch (Throwable $error) {
            throw new RuntimeException("OpenObserve API returned invalid JSON ({$method} {$path}).", previous: $error);
        }
    }

    private function client(): HttpClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $builder = ClientBuilder::create()
            ->withBaseUri(rtrim((string) config('openobserve.url'), '/'))
            ->withBasicAuth((string) config('openobserve.email'), (string) config('openobserve.password'));
        if (! ClientBuilder::isFaked()) {
            $builder = $builder->withTimeout((float) max(1, (int) config('openobserve.timeout', 3)));
        }

        return $this->client = $builder->build();
    }

    private function alertsPath(): string
    {
        return '/api/v2/' . rawurlencode((string) config('openobserve.org')) . '/alerts';
    }

    private function path(string $suffix): string
    {
        return '/api/' . rawurlencode((string) config('openobserve.org')) . $suffix;
    }
}

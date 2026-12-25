<?php

declare(strict_types=1);

namespace App\Services\Observability;

final class ObservabilityVerifier
{
    public const DEFAULT_DESTINATION = 'javmeta_telegram';

    public function __construct(
        private readonly ObservabilityComparator $comparator = new ObservabilityComparator(),
        private readonly string $defaultDestination = self::DEFAULT_DESTINATION,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $expectedDashboards
     * @param  list<array<string, mixed>>  $expectedAlerts
     * @param  list<array<string, mixed>>  $installedDashboards
     * @param  list<array<string, mixed>>  $installedAlerts
     * @param  list<array<string, mixed>>  $installedDestinations
     * @param  list<array<string, mixed>>  $installedTemplates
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
    public function verify(
        array $expectedDashboards,
        array $expectedAlerts,
        array $installedDashboards,
        array $installedAlerts,
        array $installedDestinations,
        array $installedTemplates,
    ): array {
        $missingDashboards = $this->findMissingDashboards($expectedDashboards, $installedDashboards);
        $alertsByName = $this->indexByStringKey($installedAlerts, 'name');
        $destinationsByName = $this->indexByStringKey($installedDestinations, 'name');
        $templatesByName = $this->indexByStringKey($installedTemplates, 'name');

        $missingRules = [];
        $disabledRules = [];
        $unroutedRules = [];
        $placeholderDestinations = [];

        foreach ($expectedAlerts as $definition) {
            $name = (string) $definition['name'];
            $installed = $alertsByName[$name] ?? null;
            if ($installed === null) {
                $missingRules[] = $name;

                continue;
            }

            if (($definition['enabled'] ?? true) === true && ($installed['enabled'] ?? false) !== true) {
                $disabledRules[] = $name;
            }

            foreach (
                $this->routingProblems(
                    $definition,
                    $installed,
                    $destinationsByName,
                    $templatesByName,
                    $placeholderDestinations,
                ) as $reason
            ) {
                $unroutedRules[] = ['rule' => $name, 'reason' => $reason];
            }
        }

        $placeholders = array_values($placeholderDestinations);
        $ok = $missingDashboards === []
            && $missingRules === []
            && $disabledRules === []
            && $unroutedRules === []
            && $placeholders === [];

        return [
            'ok' => $ok,
            'dashboards_expected' => count($expectedDashboards),
            'alerts_expected' => count($expectedAlerts),
            'missing_dashboards' => $missingDashboards,
            'missing_rules' => $missingRules,
            'disabled_rules' => $disabledRules,
            'unrouted_rules' => $unroutedRules,
            'placeholder_destinations' => $placeholders,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $expected
     * @param  list<array<string, mixed>>  $installed
     * @return list<string>
     */
    private function findMissingDashboards(array $expected, array $installed): array
    {
        $installedTitles = [];
        foreach ($installed as $dashboard) {
            $title = $dashboard['title'] ?? null;
            if (is_string($title) && $title !== '') {
                $installedTitles[$title] = true;
            }
        }

        $missing = [];
        foreach ($expected as $definition) {
            $title = (string) $definition['title'];
            if (! isset($installedTitles[$title])) {
                $missing[] = $title;
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $installed
     * @param  array<string, array<string, mixed>>  $destinationsByName
     * @param  array<string, array<string, mixed>>  $templatesByName
     * @param  array<string, array{destination: string, reason: string}>  $placeholderDestinations
     * @return list<string>
     */
    private function routingProblems(
        array $definition,
        array $installed,
        array $destinationsByName,
        array $templatesByName,
        array &$placeholderDestinations,
    ): array {
        $installedNames = $this->destinationNames($installed['destinations'] ?? null);
        if ($installedNames === []) {
            return ['no destinations configured'];
        }

        $problems = [];
        foreach ($this->destinationNames($definition['destinations'] ?? [$this->defaultDestination]) as $required) {
            if (! in_array($required, $installedNames, true)) {
                $problems[] = sprintf('missing required destination "%s"', $required);
            }
        }

        foreach ($installedNames as $destinationName) {
            $destination = $destinationsByName[$destinationName] ?? null;
            if ($destination === null) {
                $problems[] = sprintf('destination "%s" does not exist in OpenObserve', $destinationName);

                continue;
            }

            $templateName = is_string($destination['template'] ?? null) ? $destination['template'] : '';
            $template = $templateName !== '' ? ($templatesByName[$templateName] ?? null) : null;
            $problem = $this->comparator->destinationProblem($destination, $template);
            if ($problem !== null) {
                $placeholderDestinations[$destinationName] = [
                    'destination' => $destinationName,
                    'reason' => $problem,
                ];
                $problems[] = sprintf('destination "%s": %s', $destinationName, $problem);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function destinationNames(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $names = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $names[] = trim($item);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, mixed>>
     */
    private function indexByStringKey(array $items, string $key): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $value = $item[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $indexed[$value] = $item;
            }
        }

        return $indexed;
    }
}

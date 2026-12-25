<?php

declare(strict_types=1);

namespace App\Services\Observability;

final class ObservabilityComparator
{
    /** @var list<string> */
    private const PLACEHOLDER_TOKENS = [
        'placeholder',
        'replace-with',
        'changeme',
        'your_',
        'your-',
        'todo',
        'example.invalid',
        'example.com',
        'example.org',
        'example.net',
    ];

    /**
     * @param  array<string, mixed>  $desired
     * @param  array<string, mixed>  $existing
     */
    public function templateMatches(array $desired, array $existing): bool
    {
        foreach (['name', 'title', 'type'] as $field) {
            if (($existing[$field] ?? null) !== ($desired[$field] ?? null)) {
                return false;
            }
        }

        return $this->jsonOrStringMatches($desired['body'] ?? null, $existing['body'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $desired
     * @param  array<string, mixed>  $existing
     */
    public function destinationMatches(array $desired, array $existing): bool
    {
        if (
            ($existing['name'] ?? null) !== ($desired['name'] ?? null)
            || ($existing['url'] ?? null) !== ($desired['url'] ?? null)
            || ($existing['type'] ?? null) !== ($desired['type'] ?? null)
            || ($existing['template'] ?? null) !== ($desired['template'] ?? null)
        ) {
            return false;
        }

        $existingMethod = is_string($existing['method'] ?? null) ? strtolower($existing['method']) : '';
        $desiredMethod = is_string($desired['method'] ?? null) ? strtolower($desired['method']) : '';
        if ($existingMethod !== $desiredMethod) {
            return false;
        }

        return (bool) ($existing['skip_tls_verify'] ?? false) === (bool) ($desired['skip_tls_verify'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $desired
     * @param  array<string, mixed>  $existing
     */
    public function dashboardMatches(array $desired, array $existing): bool
    {
        $payload = $this->extractDashboardPayload($existing);
        if ($payload === null) {
            return false;
        }

        return $this->subsetMatches($desired, $payload);
    }

    /**
     * @param  array<string, mixed>  $desired
     * @param  array<string, mixed>  $existing
     */
    public function alertMatches(array $desired, array $existing): bool
    {
        return $this->subsetMatches($desired, $existing);
    }

    /**
     * @param  array<string, mixed>  $destination
     * @param  array<string, mixed>|null  $template
     */
    public function destinationProblem(array $destination, ?array $template = null): ?string
    {
        $url = $destination['url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            return 'destination has an empty URL';
        }

        $urlProblem = $this->urlProblem(trim($url));
        if ($urlProblem !== null) {
            return $urlProblem;
        }

        return $this->templateBindingProblem($destination, $template);
    }

    public function containsPlaceholder(string $value): bool
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return true;
        }

        $lower = strtolower($trimmed);
        foreach (self::PLACEHOLDER_TOKENS as $token) {
            if (str_contains($lower, $token)) {
                return true;
            }
        }

        return preg_match('/(<[^>]+>|\$\{[^}]+\}|\{\{[^}]+\}\}|@[A-Z0-9_]+@)/', $trimmed) === 1;
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>|null
     */
    private function extractDashboardPayload(array $existing): ?array
    {
        $version = $existing['version'] ?? null;
        if (is_int($version) && is_array($existing['v' . $version] ?? null)) {
            /** @var array<string, mixed> $versioned */
            $versioned = $existing['v' . $version];
            if (! array_key_exists('version', $versioned)) {
                $versioned['version'] = $version;
            }

            return $versioned;
        }

        if (is_array($existing['tabs'] ?? null)) {
            return $existing;
        }

        return null;
    }

    private function jsonOrStringMatches(mixed $desired, mixed $existing): bool
    {
        if (! is_string($desired) || ! is_string($existing)) {
            return false;
        }

        $decodedDesired = json_decode($desired, true);
        $decodedExisting = json_decode($existing, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decodedDesired) && is_array($decodedExisting)) {
            return $this->valuesMatch($decodedDesired, $decodedExisting, true);
        }

        return $desired === $existing;
    }

    /**
     * @param  array<array-key, mixed>  $desired
     * @param  array<array-key, mixed>  $existing
     */
    private function subsetMatches(array $desired, array $existing): bool
    {
        return $this->arraysMatch($desired, $existing, false);
    }

    /**
     * @param  array<array-key, mixed>  $desired
     * @param  array<array-key, mixed>  $existing
     */
    private function arraysMatch(array $desired, array $existing, bool $exact): bool
    {
        if (array_is_list($desired)) {
            return $this->listMatches($desired, $existing, $exact);
        }

        if ($exact && count($desired) !== count($existing)) {
            return false;
        }

        foreach ($desired as $key => $value) {
            if (! array_key_exists($key, $existing)) {
                return false;
            }
            if (! $this->valuesMatch($value, $existing[$key], $exact)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<mixed>  $desired
     * @param  array<array-key, mixed>  $existing
     */
    private function listMatches(array $desired, array $existing, bool $exact): bool
    {
        if (! array_is_list($existing) || count($desired) !== count($existing)) {
            return false;
        }

        foreach ($desired as $index => $value) {
            if (! $this->valuesMatch($value, $existing[$index], $exact)) {
                return false;
            }
        }

        return true;
    }

    private function valuesMatch(mixed $desired, mixed $existing, bool $exact): bool
    {
        if (is_array($desired)) {
            return is_array($existing) && $this->arraysMatch($desired, $existing, $exact);
        }

        if ((is_int($desired) || is_float($desired)) && (is_int($existing) || is_float($existing))) {
            return (float) $desired === (float) $existing;
        }

        return $desired === $existing;
    }

    private function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return 'destination URL is invalid';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'destination URL must use http or https with a host';
        }

        if (str_ends_with($host, '.invalid')) {
            return 'destination URL uses a reserved placeholder host';
        }

        $path = (string) ($parts['path'] ?? '');
        if (preg_match('#^(.*)/bot([^/]*)/sendMessage$#i', $path, $matches) === 1) {
            return $this->telegramUrlProblem($parts, $matches[1], $matches[2]);
        }

        if ($this->containsPlaceholder($url)) {
            return 'destination URL contains a placeholder';
        }

        return null;
    }

    /**
     * @param  array<string, int|string>  $parts
     */
    private function telegramUrlProblem(array $parts, string $pathPrefix, string $token): ?string
    {
        $nonTokenParts = [
            (string) ($parts['host'] ?? ''),
            (string) ($parts['user'] ?? ''),
            (string) ($parts['pass'] ?? ''),
            $pathPrefix,
            (string) ($parts['query'] ?? ''),
            (string) ($parts['fragment'] ?? ''),
        ];
        foreach ($nonTokenParts as $part) {
            if ($part !== '' && $this->containsPlaceholder($part)) {
                return 'destination URL contains a placeholder';
            }
        }

        if (preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token) !== 1) {
            return 'Telegram destination bot token is empty or a placeholder';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $destination
     * @param  array<string, mixed>|null  $template
     */
    private function templateBindingProblem(array $destination, ?array $template): ?string
    {
        $templateName = $destination['template'] ?? null;
        if (! is_string($templateName) || trim($templateName) === '') {
            return null;
        }

        if ($template === null) {
            return sprintf('referenced template "%s" does not exist', $templateName);
        }

        $body = $template['body'] ?? null;
        if (! is_string($body) || trim($body) === '') {
            return sprintf('referenced template "%s" has an empty body', $templateName);
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded) && array_key_exists('chat_id', $decoded)) {
            $chatId = is_scalar($decoded['chat_id']) ? (string) $decoded['chat_id'] : '';
            if ($this->containsPlaceholder($chatId)) {
                return sprintf('referenced template "%s" has an empty or placeholder chat_id', $templateName);
            }
        }

        return null;
    }
}

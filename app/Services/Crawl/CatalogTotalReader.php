<?php

declare(strict_types=1);

namespace App\Services\Crawl;

/** Reads the catalogue total a page states, by the rule of its source (config/javmeta_catalog_size.php). Never derives one. */
final class CatalogTotalReader
{
    /**
     * @param array{text?: string, json?: string, header?: string} $rule
     * @param array<string, list<string>> $headers
     */
    public function read(array $rule, string $body, array $headers): ?int
    {
        $stated = match (true) {
            isset($rule['json']) => $this->fromJson($rule['json'], $body),
            isset($rule['header']) => $this->fromHeader($rule['header'], $headers),
            isset($rule['text']) => $this->fromText($rule['text'], $body),
            default => [],
        };
        $totals = array_values(array_unique(array_map(static fn(string $number): int => (int) str_replace(',', '', $number), $stated)));

        // Two different numbers mean the rule no longer points at one total.
        return count($totals) === 1 && $totals[0] > 0 ? $totals[0] : null;
    }

    /** @return list<string> */
    private function fromJson(string $key, string $body): array
    {
        $data = json_decode($body, true);

        return is_array($data) && is_int($data[$key] ?? null) ? [(string) $data[$key]] : [];
    }

    /**
     * @param array<string, list<string>> $headers
     * @return list<string>
     */
    private function fromHeader(string $name, array $headers): array
    {
        $value = array_change_key_case($headers)[strtolower($name)][0] ?? '';

        return ctype_digit($value) ? [$value] : [];
    }

    /** @return list<string> */
    private function fromText(string $pattern, string $body): array
    {
        $visible = (string) preg_replace(['#<(script|style)\b.*?</\1\s*>#is', '/<!--.*?-->/s', '/<[^>]+>/'], ' ', $body);
        $visible = (string) preg_replace('/\s+/u', ' ', html_entity_decode($visible, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        preg_match_all($pattern, $visible, $matches);

        return $matches[1] ?? [];
    }
}

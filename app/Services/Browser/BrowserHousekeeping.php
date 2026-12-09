<?php

declare(strict_types=1);

namespace App\Services\Browser;

use App\Events\CrawlIncidentOccurred;
use App\Models\CrawlEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The application's own cleaning of the browser services: it destroys FlareSolverr sessions that stayed open too long,
 * reads the Playwright status, keeps the last figures for the metrics and writes one crawl event when a threshold is crossed.
 *
 * FlareSolverr does not report when a session was created, so a session's age is measured from the first run that saw it.
 */
final class BrowserHousekeeping
{
    /** Bounds the successful destructions and, separately, the destroy requests sent, failed ones included. */
    public const MAX_DESTROYED_PER_RUN = 50;
    /** Seconds after which no further destroy request is sent in one run; the rest waits for the next run. */
    public const TIME_BUDGET_SECONDS = 60;

    private const SNAPSHOT_KEY = 'browser_housekeeping.snapshot';
    private const SEEN_KEY = 'browser_housekeeping.seen';
    private const BREACH_KEY = 'browser_housekeeping.breaches';

    /** @return array{at: int, sessions_open: int|null, sessions_destroyed: int, playwright_queued: int|null, playwright_active: int|null, playwright_rss_mb: float|null}|null */
    public function snapshot(): ?array
    {
        $snapshot = Cache::get(self::SNAPSHOT_KEY);

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @return array{at: int, sessions_open: int|null, sessions_destroyed: int, playwright_queued: int|null, playwright_active: int|null, playwright_rss_mb: float|null}|null
     *                                                                                                                                                                         null when the housekeeping is off or no browser service is configured
     */
    public function run(): ?array
    {
        $flareUrl = trim((string) config('javmeta_browser.flaresolverr_url', ''));
        $playwrightUrl = trim((string) config('javmeta_browser.playwright_url', ''));
        if (! (bool) config('javmeta_browser.housekeeping_enabled', true) || ($flareUrl === '' && $playwrightUrl === '')) {
            return null;
        }

        [$open, $destroyed] = $flareUrl === '' ? [null, 0] : $this->cleanSessions($flareUrl);
        $status = $playwrightUrl === '' ? [] : $this->playwrightStatus($playwrightUrl);
        $snapshot = [
            'at' => now()->timestamp,
            'sessions_open' => $open,
            'sessions_destroyed' => $destroyed,
            'playwright_queued' => $status['queued'] ?? null,
            'playwright_active' => $status['in_flight'] ?? null,
            'playwright_rss_mb' => $status['rss_mb'] ?? null,
        ];
        Cache::put(self::SNAPSHOT_KEY, $snapshot, now()->addMinutes(20));
        $this->reportThresholds($snapshot);

        return $snapshot;
    }

    /** @return array{0: int|null, 1: int} sessions still open (null when unknown) and sessions destroyed */
    private function cleanSessions(string $url): array
    {
        $listed = $this->flare($url, ['cmd' => 'sessions.list']);
        $ids = is_array($listed['sessions'] ?? null) ? array_values(array_filter($listed['sessions'], 'is_string')) : null;
        if ($ids === null) {
            return [null, 0];
        }

        $now = now()->timestamp;
        $previous = Cache::get(self::SEEN_KEY, []);
        $seen = [];
        foreach ($ids as $id) {
            $seen[$id] = is_int($previous[$id] ?? null) ? $previous[$id] : $now;
        }

        $maxAge = max(1, (int) config('javmeta_browser.session_max_age_minutes', 10)) * 60;
        $destroyed = 0;
        $attempts = 0;
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        foreach ($seen as $id => $firstSeen) {
            if ($destroyed >= self::MAX_DESTROYED_PER_RUN || $attempts >= self::MAX_DESTROYED_PER_RUN || microtime(true) >= $deadline) {
                break;
            }
            if ($now - $firstSeen < $maxAge) {
                continue;
            }
            $attempts++;
            if (($this->flare($url, ['cmd' => 'sessions.destroy', 'session' => (string) $id])['status'] ?? null) === 'ok') {
                unset($seen[$id]);
                $destroyed++;
            }
        }
        Cache::put(self::SEEN_KEY, $seen, now()->addDay());

        return [count($seen), $destroyed];
    }

    /** @return array<string, mixed> */
    private function playwrightStatus(string $url): array
    {
        try {
            $response = Http::timeout($this->timeoutSeconds())->acceptJson()->get(rtrim($url, '/') . '/health');
            $body = $response->json();
        } catch (Throwable) {
            return [];
        }
        if (! is_array($body)) {
            return [];
        }

        return [
            'queued' => is_numeric($body['queued'] ?? null) ? (int) $body['queued'] : null,
            'in_flight' => is_numeric($body['in_flight'] ?? null) ? (int) $body['in_flight'] : null,
            'rss_mb' => is_numeric($body['rss_mb'] ?? null) ? (float) $body['rss_mb'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function flare(string $url, array $payload): array
    {
        try {
            $body = Http::timeout($this->timeoutSeconds())->acceptJson()->post($url, $payload)->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($body) ? $body : [];
    }

    private function timeoutSeconds(): int
    {
        return max(1, (int) ceil((int) config('javmeta_browser.config_api_client_ms', 5_000) / 1000));
    }

    /** @param array<string, mixed> $snapshot */
    private function reportThresholds(array $snapshot): void
    {
        $limits = [
            'sessions_open' => (int) config('javmeta_browser.alert_sessions_open', 20),
            'playwright_queued' => (int) config('javmeta_browser.alert_playwright_queued', 50),
            'playwright_rss_mb' => (int) config('javmeta_browser.alert_playwright_rss_mb', 1500),
        ];
        $previous = Cache::get(self::BREACH_KEY, []);
        $previous = is_array($previous) ? $previous : [];
        $breaches = [];
        foreach ($limits as $metric => $threshold) {
            $value = $snapshot[$metric];
            $wasBreached = in_array($metric, $previous, true);
            if ($threshold <= 0) {
                continue;
            }
            if ($value === null) {
                // An unreadable figure proves neither a breach nor a recovery: keep what was known.
                if ($wasBreached) {
                    $breaches[] = $metric;
                }

                continue;
            }
            if ($value <= $threshold) {
                continue;
            }
            $breaches[] = $metric;
            if (! $wasBreached) {
                Event::dispatch(new CrawlIncidentOccurred('browser', CrawlEvent::KIND_BROWSER_THRESHOLD, null, [
                    'metric' => $metric,
                    'value' => $value,
                    'threshold' => $threshold,
                ]));
            }
        }
        Cache::put(self::BREACH_KEY, $breaches, now()->addDay());
    }
}

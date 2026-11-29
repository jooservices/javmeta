# Browser service housekeeping

Browser fetches (Playwright and FlareSolverr) leak when a caller gives up on a call the service is still running. Three layers keep that in check: the timeout order, the application housekeeping and the cleaner on the browser host.

## 1. Timeout order

A caller must outlast the service it waits on by at least 10 seconds, so the service gives up first and the caller receives its answer:

| Setting | Default | Rule |
|---|---|---|
| `browser.playwright_request_timeout_ms` | 90000 | Service timeout. |
| `browser.flaresolverr_max_timeout_ms` | 60000 | Service timeout. |
| `browser.gateway_wait_timeout_ms` | 110000 | At least 10000 ms above the larger service timeout. |
| `browser.gateway_client_timeout_ms` | 120000 | At least 10000 ms above the gateway wait. |

Settings that break the rule are refused when saved, and a guard test checks the shipped defaults. When the worker still gives up on a browser row (a worker timeout while the call is outstanding), the attempt is recorded in `crawl_fetch_attempts` with error code `client_abort` and counted by `javmeta_fetch_client_abort`. A worker timeout after the browser call returned records nothing.

## 2. Application housekeeping

`php artisan crawler:browser-housekeeping` runs every 5 minutes (scheduler, no overlap). It is a no-op when `crawl.browser_housekeeping_enabled` is off or no browser service URL is configured.

- **FlareSolverr sessions.** It lists the open sessions and destroys those older than `browser.session_max_age_minutes` (default 10), at most 50 destroy requests per run (failed ones count) and 60 seconds of work; sessions not reached wait for the next run. FlareSolverr does not report a session's creation time, so the age counts from the first run that saw the session. While runs are uninterrupted the error is at most one run interval; a session that already existed before the first successful run, or was created while runs were not happening, can be older than recorded. If FlareSolverr cannot be reached nothing is destroyed and the figures are reported as unknown.
- **Playwright status.** It reads `GET <playwright_url>/health` and keeps the queue length, the active calls and the RSS memory.
- **Events.** When a figure crosses its threshold the command writes one crawl event of kind `browser_threshold` (source `browser`, detail `metric`, `value`, `threshold`). It writes it once per breach and again only after the figure has recovered. A threshold of 0 turns that check off.

| Setting | Default |
|---|---|
| `browser.alert_sessions_open` | 20 |
| `browser.alert_playwright_queued` | 50 |
| `browser.alert_playwright_rss_mb` | 1500 |

Running the command twice in a row is safe: sessions already destroyed are not touched again and no event repeats.

## 3. Host cleaner

The cleaner on the browser host is the 45-minute watchdog (`deploy/vmtools/xcrawler-browser-watchdog`, run every 5 minutes by `xcrawler-clean-browser-tmp.timer`). It ends processes of the browser services older than 45 minutes, removes leaked Chromium temp data and writes the `xcrawler_browser_*` textfile metrics for the node exporter. The `vmtools` role (`deploy/vmtools.sh`, see `deploy/production/README.md`) installs it with the services it watches. Suggested alert thresholds on its own figures:

- more than 40 Chrome root processes;
- the last cleaner run older than 1 hour;
- more than 5000 entries in the temporary directory.

## Checking for a leak

1. `crawler:browser-housekeeping` output: sessions open should fall back after each run; a number that only rises means sessions are created faster than they age out.
2. Metrics `javmeta_browser_sessions_open`, `javmeta_browser_sessions_destroyed`, `javmeta_playwright_queued`, `javmeta_playwright_active`, `javmeta_playwright_rss_mb` (see telemetry).
3. `javmeta_fetch_client_abort` per source: abandoned calls. A source with a steady rate has a service timeout that is too long for the caller or a site that hangs.
4. `crawl_events` of kind `browser_threshold` for the moments a threshold was crossed.
5. On the browser host: Chrome root process count and the cleaner's last run time against the thresholds above.

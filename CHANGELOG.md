# Changelog

All notable changes to javmeta (XCrawler) are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).
Releases are cut from `master` (see `docs/03-operations/release-process.md`).

## [1.9.8] - 2026-12-26

### Fixed

- The Telegram alert text now uses the placeholder syntax OpenObserve substitutes, so a message names the rule, the stream and the measured value instead of printing the placeholders; a template using a name OpenObserve does not provide is refused before it can be installed (JOOXCR-781).

### Changed

- CrawlerX 1.12.0: a JAVLibrary listing page that rendered with no videos is a listing with zero items instead of a retried browser fetch, which stopped about 230 FlareSolverr fetches a day being spent on 41 performer pages that are valid and empty (JOOXCR-780).

### Database migrations

None. Rolling back to v1.9.7 needs no schema change.

## [1.9.7] - 2026-12-26

### Added

- The OpenObserve alert rules and dashboards of `deploy/observability` are installed by the deployment and refreshed daily, so an outage reaches the owner instead of nobody. `observability:import` runs as a non-fatal deploy step and on a daily schedule in the background, gains a `--verify` mode that reports missing, disabled and unrouted rules and exits non-zero, and a `--dry-run` that contacts nothing and redacts the bot token (JOOXCR-778).

### Fixed

- A second import sends nothing when the installation already matches the definitions, template bodies are compared for an exact key set, and a rule whose definition omits its destination is verified against the default one (JOOXCR-778).

### Changed

- A test pins that a failure of one fetch method does not raise the source gap when a later method of the same chain fetched the page (JOOXCR-779).

### Database migrations

None. Rolling back to v1.9.6 needs no schema change.

## [1.9.6] - 2026-12-25

### Fixed

- A failed deep listing page no longer ends the deep chain: the listing loop is not restarted from page 1 while a failed deep page still has retries left, so the deep position survives a transient site error (JOOXCR-776). Trade-off: a deep page that never recovers holds the loop for about 8 days of retries at the default settings (failed_page_retry_hours 6, doubling, 5 retries: 6 + 12 + 24 + 48 + 96 = 186 hours of waiting); a longer configured retry setting and queue delays make it longer.

### Added

- Per-source drain gauges: detail rows completed in the last hour, rate-limited attempts in the last hour and hours to drain the pending detail backlog (JOOXCR-774).

### Database migrations

None. Rolling back to v1.9.5 needs no schema change.

## [1.9.5] - 2026-12-25

### Fixed

- Every cache call of the catalogue cache is guarded on its own, so a failing cache store no longer fails the answer; a refresh fences older builds with a generation, publishes its answer under one short lock, fails when the cache refuses the answer, and the read-model marker is verified gone before a rebuild (JOOXCR-773).
- A listing page that shows only skipped codeless cards counts as progress and no longer exhausts the shallow known-page budget (JOOXCR-773).

### Changed

- The metric publisher reads the big tables less often: queue counts come from one census, and the events of the last one and five minutes are counted through a new index on `crawl_events.created_at` (JOOXCR-764).

### Database migrations

One migration: `2026_12_24_000001_add_crawl_events_created_at_index` creates the index `crawl_events_created_at_idx` with `CREATE INDEX CONCURRENTLY` (no table lock, no data change). Rolling back drops the index.

## [1.9.4] - 2026-12-25

### Fixed

- The read model refresh swaps its three tables in one transaction with a lock timeout of 2 seconds and up to 5 attempts, so a long running reader can no longer hold the swap and, behind it, every new reader of the home page; a swap that fails keeps the previous tables and the built-from mark and removes its temporary tables (JOOXCR-772).

### Changed

- Matching a performer scores a candidate pair once per run (the later passes replay the first pass from a bounded ledger) and uses PHP's native `levenshtein()` for the edit distance, with a character map for multibyte names and the previous implementation past 256 distinct characters. The scores are identical to the previous implementation on 1,225 tested name pairs, and the two slowest matching tests take about half of their time (JOOXCR-771).

### Database migrations

None. Rolling back to v1.9.3 needs no schema change.

## [1.9.3] - 2026-12-25

### Fixed

- A source that sets `skip_codeless_items` (JAVMenu) queues no detail page for a listing item that has no product code. The `JAVC-` cards of JAVMenu are another kind of page without one, and each cost one request that ended as `normalization_failed` (1,598 failed rows). The skipped items are counted in the `listing_parsed` event as `skipped_codeless`, and they neither count as new nor as known items, so a page of such cards neither ends a pass nor stops its next page (JOOXCR-770).

### Database migrations

None. Rolling back to v1.9.1 needs no schema change.

## [1.9.2] - 2026-12-24

### Changed

- The test suite takes about half of its former time (summed test time 1,132 s to 585 s): the PHPStan analyses of the controller boundary test share one cache, and the polite pauses of CrawlerX (the Maker CMS date walk and the per-host gap) are recorded on a virtual clock instead of slept in tests that fake the HTTP layer. No test was removed or weakened (JOOXCR-769).

### Database migrations

None. No application code changed; the release carries the tests only.

## [1.9.1] - 2026-12-24

### Changed

- Require CrawlerX 1.11.1: JavBus listing cards read the code printed on the card, and JavMenu cards of another kind (`JAVC-` ids) give no product code, so a listing card can no longer carry an invented code (JOOXCR-768).

### Database migrations

None. Rolling back to v1.9.0 needs no schema change.

## [1.9.0] - 2026-12-24

### Added

- Caribbeancom and Caribbeancom Premium store each movie as soon as a listing page shows it (`store_listed_movies`), so their movies are visible before the detail page has used its request gap; the detail page adds the date, the cast and the cover. JAVMenu and JavBus stay off: their cards carry no usable product code in CrawlerX 1.11.0 (JOOXCR-767).

### Database migrations

None. Rolling back to v1.8.0 needs no schema change.

## [1.8.0] - 2026-12-24

### Changed

- The whole-catalogue facets and the catalogue lists are served from a cache that the read model refresh warms, the fixed facet options are counted in one read of the movies table, and the search tables are rebuilt at about half the cost and only after the data they are built from has changed (JOOXCR-270).

### Database migrations

None. Rolling back to v1.7.0 needs no schema change: the cache keys of the catalogue keep the shape of the previous release.

## [1.7.0] - 2026-12-24

### Added

- JAV Database stores its movie listing `/movies/` (27,174 pages of 18 movies, about 489,000 movies): each movie is stored from its card with code, title, date and thumbnail. Its pages have no detail page in CrawlerX, so no detail row is queued, and a source that sets `listing_items_terminal` ends a shallow listing pass after the configured number of pages without a movie the source did not have (JOOXCR-765).

### Changed

- Require CrawlerX 1.11.0, which reads the JAV Database movie listing (JOOXCR-761).

### Database migrations

None. Rolling back to v1.6.0 needs no schema change.

## [1.6.0] - 2026-12-24

### Added

- Sources that set `store_listed_movies` (avwiki) store each movie as soon as a listing page shows it, so 20 movies cost one request instead of twenty-one. The detail page stays queued and adds the cover and the gallery. A listing job and a detail job that meet at the same new movie both succeed (JOOXCR-763).
- Full catalogue listings are seeded for Caribbeancom (`/eng/listpages/all1.htm`, 214 pages) and JAVMenu (`/uncensored`, 3,009 pages) (JOOXCR-762).

### Database migrations

None. Rolling back to v1.5.0 needs no schema change.

## [1.5.0] - 2026-12-24

### Added

- Performer pages of JAV Database store the movie cards they show, and the movie list of every JAVLibrary performer is queued. `crawler:discover-performer-movies` does the same once for the performers that are already stored, without a request to a site (JOOXCR-345).
- The coverage of each source is measured: the catalogue size the source states itself (unknown when it states none), what is discovered, stored and complete, and a sampled overlap. The counts run once a day; `crawler:catalog-coverage` and the data growth dashboard show the stored result (JOOXCR-343).

### Changed

- The feeder gives the queues of a lane one row per turn, so one kind of page can no longer use the whole budget, and a run pays for the time since the previous run, up to one minute (JOOXCR-756).
- A listing pass ends after three pages in a row without a new item. Every page is still read every 14 days, and a deep pass over a site that repeats itself ends (JOOXCR-760).

### Fixed

- A listing page that failed is tried again with a growing pause, so the pages behind it are read (JOOXCR-760).
- CrawlerX 1.10.2: the listings of madonna and its sister sites, Indies, DEEP'S and Smartflash no longer stop early, and AiSex performer statistics are read again (JOOXCR-758, JOOXCR-747).
- Fetch methods that keep failing for a source are tried last, and a page our own parser cannot read no longer slows the source down (JOOXCR-759).

### Database migrations

None. Rolling back to v1.4.2 needs no schema change.

## [1.4.2] - 2026-12-23

### Fixed

- Crawl workers that save movies with the same or look-alike performers at the same time no longer deadlock in PostgreSQL. Performers are marked for review after the movie transaction has committed, one row per statement and only when they are not marked yet; the known cast is locked in id order; and a save the database still cancels is run again up to three times before the job fails (JOOXCR-757).
- Claiming a crawl row no longer reads the whole `crawl_queue` table to count the claimed rows: they have their own partial index (JOOXCR-757).

### Database migrations

- `2026_12_23_000001_add_crawl_queue_claimed_index` adds `crawl_queue_claimed_source_lane_idx` with `CREATE INDEX CONCURRENTLY`; it changes no data and does not block the crawl. Rollback: `DROP INDEX CONCURRENTLY IF EXISTS crawl_queue_claimed_source_lane_idx`, or leave the index in place, because v1.4.1 works with it.

## [1.4.1] - 2026-12-23

### Added

- 38 of the 40 CrawlerX 1.10.1 adapters that had no source entry are registered in `config/javmeta_sources.php` and start switched off; each is switched on with `crawler:source-toggle`. `mgstage` answers HTTP 403 to the production nodes and stays off. `commons` and `wikidata` are not registered, because the listing job cannot enqueue what their listings return (JOOXCR-755).

### Database migrations

None. Rolling back to v1.4.0 needs no schema change.

## [1.4.0] - 2026-12-12

### Changed

- Every direct Composer dependency (Laravel framework 13.48.0, mongodb/mongodb 2.6.0, Pint, PHPUnit, PHPStan PHPUnit extension, CaptainHook) and every npm dependency of the UI and of the UI test project (Mantine 9.9.1, Vite 8.4.4, Playwright 1.66.0 and others) is at its latest release; `composer audit` reports no advisory (it reported 31 before) and `npm outdated` is empty in both projects (JOOXCR-732).
- The PostgreSQL role connection alert now fires at 90% of the role limit instead of 60%, keeping the worker ceiling below the alert threshold and the threshold below the role limit (170 < 180 < 200 with the deployed reserve of 30); a unit test guards the repository values. The gauges `javmeta_worker_processes_configured` and `javmeta_worker_processes_fitted` are published alongside the existing connection budget metrics (JOOXCR-753).
- The stored setting `alerts.pg_connections_max`, when it contains an absolute number, still overrides the percentage and must be cleared in Settings for the new threshold to apply. `queue.workers_per_queue` is set to 1 on the production nodes, the layout they already run (JOOXCR-753).
- The CI workflow runs the shell gate `composer test:shell` (ShellCheck and the shell tests of the deploy, backup and install scripts) in the Lint job, so a ShellCheck regression turns the pull request red; it was not run by CI before. The CI image gets `python3`, which the shell test of `docker/dev/shared-run` needs (JOOXCR-752).
- Documentation: one Sentry project, `xcrawler`, serves production, staging and UAT; the environment (`SENTRY_ENVIRONMENT` = `production`, `staging` or `uat`) tells them apart. This replaces the separate `xcrawler_staging` project of the rules of JOOXCR-742 (JOOXCR-749).

### Fixed

- Alert recovery policy state stays pending while any previously notified channel still has recovery attempts, so a channel that failed can retry after cooldown without duplicating recovery messages to channels that already accepted them. Exhausted channel failures are recorded in that channel's alert state (JOOXCR-734).
- Stale rate alerts now close based on `last_sampled_at`, which is refreshed whenever a rule is measured; legacy events with no sample timestamp continue to use `started_at` (JOOXCR-740).
- The installer refreshes systemd unit files as the operator, while no other deployment holds the target lock, before handing deployment to the service account. Its privilege check now asks only for the complete `systemctl` commands generated in that account's sudoers, so normal `--apply` restarts units without a grant for the path-dependent `refresh-units.sh` script (JOOXCR-739).
- The PostgreSQL role connection limit is cast back to an integer when it comes from the cache. A Redis cache store returns the cached number as a string, so `PostgresConnectionUsage::currentRoleLimit()` violated its own `?int` return type on every call after the first: `php artisan alerts:evaluate` crashed and stopped evaluating every alert on the node, and the connection budget silently fell back to the configured limit of 120 instead of the real 200. Found by the 1.4.0 canary on the primary node and fixed before the release (JOOXCR-753).
- The stored Horizon worker layout is no longer discarded when configured demand exceeds the PostgreSQL connection budget. The budget reads the role limit from PostgreSQL instead of a hard-coded 120, so a role allowed 200 connections gets the real limit; an over-budget layout is shrunk to fit, keeping at least one process per supervisor and never more than configured, instead of being replaced by the code-default layout. `horizon:reconcile-workers` reconciles toward that fitted layout instead of refusing every change. The condition is logged once per node and layout per hour instead of on every application boot, which on the primary node wrote 45,767 identical warning lines and 1,283 refusals in 24 hours. A budget that cannot hold one process per supervisor is refused loudly instead of silently falling back (JOOXCR-753).
- The shell gate `composer test:shell` passes again with ShellCheck 0.9.0 (it reported 24 findings in 6 files on develop; CI does not run it) without any new suppression comment: `NODE_ROLE_CHANGED` is exported, `A && B || C` chains became `if` statements, the newest daily backup is picked with `find` instead of parsing `ls`, and the node role change tracking has tests (JOOXCR-750).
- Healthy queue dependency checks no longer stop later loop listeners; the PostgreSQL session of an idle queue worker is released after 30 seconds without a job (every attempt, a retryable exception included, restarts that timer), the role connection alert initially defaulted to 60% of the current role limit (raised to 90% in JOOXCR-753; a percentage that rounds to zero still alerts at one connection; the legacy absolute override can be cleared in Settings), the metric `javmeta_postgres_role_connection_utilization` keeps three decimals, and the Command Center shows the role usage in Vietnamese and English. The release assumes Redis for the queue and the cache, as on the production nodes (JOOXCR-372).

### Database migrations

One additive migration: `2026_12_17_000001_add_last_sampled_at_to_alert_events` adds nullable `alert_events.last_sampled_at`; existing application versions ignore the column during rollback.

## [1.3.1] - 2026-12-11

### Changed

- Sentry is mandatory on every node (JOOXCR-742): `deploy/manifest.json` marks the service `mandatory`, so the installer turns it on, refuses `SERVICE_SENTRY_ENABLED=0` and stops before it changes anything when `JAVMETA_SENTRY_DSN` is empty; `staging:readiness` and `javmeta:smoke` fail (they no longer skip) the `sentry` check on a node whose `APP_ENV` is not `local` or `testing`. The rule that nothing on production is switched off without the owner's approval is in `docs/03-operations/production-rules.md`.
- Raise `jooservices/crawlerx` to `^1.10.1`: AiSex reads the redesigned Avnator listing and profile, and Yuira reads its new `/products/` listing and product markup, so both sources crawl again (JOOXCR-744, JOOXCR-745). The Yuira listing seed is `https://yuira.jp/products/` (it was `/allproduct/?orderby=date`); the CrawlerX fixtures of `aisex` and `yuira` are refreshed and their last-page captures are declared single-page in the pagination contract test.
- Notes on release 1.3.0 added after its review (JOOXCR-740). The quiet closing of a stale rate alert compares the start of the event, not the time of its last sample, with `javmeta_alerts.stale_event_hours`; JOOXCR-740 tracks the change to the last sample. The migration `2026_11_28_000001_retire_backlog_depth_alert` also marks the pending recovery of already resolved `backlog_depth:*` alerts as completed, so those recovery notices are not sent. It deletes the `crawl.backlog_by_source_high` template together with its revisions, so after a rollback the template seed restores the default text and settings only and operator edits are lost; the NAS backup `db-xcrawler` of 2026-12-09 holds them.

### Database migrations

None. Rolling back to v1.3.0 needs no schema change.

## [1.3.0] - 2026-12-09

### Added

- Backlog alerts for enabled sources by age and growth: `backlog_age` (the oldest due item has waited longer than `alerts.backlog_age_max_minutes`, default 1440) and `backlog_growth` (the due backlog grew by more than `alerts.backlog_growth_max_per_hour`, default 1000, against a sample kept in the cache). A threshold of 0 turns a rule off. They replace the `backlog_depth` rule, which alerted on a source that was merely caught up (JOOXCR-330).
- Entity crawl safety alerts (success rate and blocked ratio of movies and performers) that honor the entity notification policies, retry a channel that failed and keep the historical template text (JOOXCR-319).
- Priority levels for the direct lane: a crawl row is high, normal or low, computed at claim time from database settings (a source in the high or low list, a recrawl while `queue.priority_recrawl_is_low` is on). Workers claim high before normal before low, per-level caps limit the claimed and unfinished direct rows of a level (0 is no cap), and per-level metrics are exported (JOOXCR-328).
- `crawler:coverage-report` and per-source coverage metrics with a verdict: `not_fully_crawled`, `exhausted` (nothing pending and no new movie for `queue.coverage_exhausted_after_days`, default 7) or `unknown` (JOOXCR-327).
- `crawler:browser-housekeeping` with metrics and threshold events for the browser host (JOOXCR-687); abandoned browser calls are recorded as `client_abort` and the timeout margin is enforced (JOOXCR-686).
- Fleet metric streams with family toggles and structured crawl logs (JOOXCR-689), fleet dashboards with `dashboards:sync` and fleet alert rules (JOOXCR-690).
- Deploy tooling: read-only parity validation and `fleet.sh validate` (JOOXCR-693), the `vmtools` role for the browser host (JOOXCR-694), the fleet rolling deploy with gates, rollback and status (JOOXCR-695), and adoption fixes that keep the `APP_KEY` padding and optional services and write the service sudoers (JOOXCR-692).
- The shared embedding service with health, models and metrics endpoints and its systemd unit (JOOXCR-696), and `POST /v1/embeddings` with size limits and admission control (JOOXCR-697).
- A crawl queue row whose job fails before it started is released at once instead of waiting for the reclaim window (JOOXCR-736).

### Changed

- The egress address of a fetch attempt is recorded by its method (`http` and `curl_impersonate` leave from the node, every other method from the browser host) and not only by the lane (JOOXCR-325).
- A claim whose job has not started is reclaimed after at most 1.5 times the stale-claim timeout (22.5 minutes by default) instead of up to five hours behind a full queue, and an open rate alert that has had no sample for `javmeta_alerts.stale_event_hours` (24) hours closes without a message (JOOXCR-737).
- The CI job "Lint and test" has 60 minutes (JOOXCR-735).
- Raise `jooservices/crawlerx` to `^1.10.0` and `jooservices/client` to `^4.6.0`, declare `ext-mbstring` (the PHP images assert at build time that it is loaded) and update every other Composer and npm package to its latest release (JOOXCR-730, JOOXCR-732).
- `jooservices/dto` stays at `^3.0`: `jooservices/laravel-logging` v4.0.0 requires DTO `^3.0` and `jooservices/laravel-notifications` v1.0.1 requires DTO `^3.2`, and neither has a release for DTO v4 yet (JOOXCR-730).
- PHP stays on 8.5.13: the pinned phpredis 6.3.0 does not compile on PHP 8.6.0 (JOOXCR-730).
- Remove two conditions that the newer PHPStan proves redundant (`BackfillPerformerNormalizationCommand::sameValue`, `PerformerIdentityMatcher`); behaviour is unchanged.

### Removed

- The retired legacy UI shell, `/ui-api`, `/ui-me` and `/ui-admin` routes, controllers, middleware and static assets (JOOXCR-728).

### Fixed

- The deploy installer no longer runs `ui-tests/render-smoke.mjs`, which rendered the views of the removed legacy UI and made every install of this release stop before its migrations; the two scripts that only exercised that UI are deleted (JOOXCR-738).

### Database migrations

Two migrations, applied by the deploy on the primary node:

- `2026_11_28_000001_retire_backlog_depth_alert` closes every open `backlog_depth:*` alert without a recovery notice and deletes the `crawl.backlog_by_source_high` template.
- `2026_12_09_000001_upgrade_entity_alert_notifications` adds the nullable column `notification_policy_events.warning_sent_at`, seeds the notification templates and updates the two entity success-rate templates only where they still hold the historical text.

Rolling back to v1.2.1 needs no schema change: the previous code ignores the new column. The retired template is the exception: v1.2.1 still evaluates `backlog_depth` and would send it without its template, so after a rollback run the template seed that the v1.2.1 migrations use (`app(App\Services\Notifications\NotificationTemplateService::class)->seed()`) to restore it.

## [1.2.1] - 2026-12-08

### Fixed

- Recording a view of a movie whose code is longer than 64 characters no longer ends in a server error: the view counter held 64 characters while about 5,500 movies (the JavBTC, TokyoHot, FFJav and 141JAV movies with a derived code `SITE-DERIVED-<sha256>` of 78 to 81 characters) have longer codes, so their views were never counted (JOOXCR-733).

### Database migrations

One migration, `2026_12_08_000001_widen_movie_view_count_code`: it widens `movie_view_counts.code` from varchar(64) to text, the type `movie_codes.code` already has. It is backward compatible and needs no table rewrite (measured: 33 ms for 20,000 rows on PostgreSQL 18), so rolling back to v1.2.0 needs no database change and the column is never narrowed again.

## [1.2.0] - 2026-11-28

### Added

- The new web UI: a React 19 and Mantine 9 application (`ui/`) in Vietnamese and English, served at the root of the site from `public/web` (JOOXCR-724, JOOXCR-725). Guests browse the public catalogue when the setting `ui_security.login_required` is off (while it is on, a guest sees only the sign-in page); the personal features need a signed-in user; the statistics, Command Center, settings and administration pages need an account (the last three an administrator).
- The UI API `/api/v2` with 139 operations (contract `docs/api/openapi.yaml`, inventory of the existing API `docs/api/existing-api-inventory.md`): resources and HTTP verbs, `problem+json` errors, a cookie session with a CSRF header, the scopes guest, owner and admin, `ETag` and `If-Match` on settings, rate limits (JOOXCR-726). `/api/v1`, MCP, the media worker, the node endpoints, Ops and Horizon are unchanged; a regression test keeps every route and MCP tool that existed before.
- PostgreSQL read models (`rm_movies`, `rm_performers`, `rm_perf_attr`) behind the catalogue lists, facets and search of the new UI, rebuilt every 20 minutes by the scheduled command `xcrawler:read-models:refresh` (atomic swap, one rebuild at a time).
- The setting `observability.prometheus_url`: the address of Prometheus for the infrastructure page of the Command Center (empty: the page shows that nothing is connected).
- Crawl failures are classified in Sentry as expected, real blocker, own fault or defect (JOOXCR-515).

### Changed

- `GET /` and `GET /login` serve the React UI. The command center host keeps its own sign-in page at `/login`, which signs in to `/ops`. `POST /login` and `POST /logout` are unchanged.
- The deploy installer builds the UI on the node (`npm ci` and `npm run build` in `ui/`, written to `public/web`); Node.js is already a prerequisite.
- CrawlerX 1.9.2 (JOOXCR-522, JOOXCR-371).

### Documentation

- The guest-mode route matrix lists the UI page routes.

### Database migrations

Five migrations, all additive and applied by the deploy on the primary node:

- `2026_11_26_000001_create_ui_read_model_tables` creates the three `rm_*` tables.
- `2026_11_27_030001_create_ui_preferences_and_view_history` creates `ui_preferences` and `view_history`.
- `2026_11_27_040001_create_download_requests_and_extend_download_items` creates `download_requests` and adds `state`, `progress`, `size_bytes` and `updated_at` (with defaults) to `download_items`; its `movie_code` column becomes nullable.
- `2026_11_27_060001_create_audit_log_and_setting_revisions` creates `audit_log` and `setting_revisions`.
- `2026_11_27_070001_create_movie_view_counts` creates `movie_view_counts`.

Rolling back to v1.1.1 needs no database change: the previous code ignores the new tables and columns and always sets `movie_code`. The new tables and columns stay in place after a rollback. The built UI in `public/web` also stays and is not served by the previous code (it redirects `/` to `/app`). The read models are rebuilt from the catalogue by `xcrawler:read-models:refresh`, but do not drop them: the catalogue queries of the new UI read them directly, so requests fail while a table is missing, and the scheduled refresh fails without `rm_perf_attr`, until the migration `2026_11_26_000001_create_ui_read_model_tables` creates the tables again.

## [1.1.1] - 2026-11-27

### Fixed

- Gentosha and Tokuma Shoten magazines are accepted by any 13-digit JAN code, not only ISBN-13 numbers (GENTOSHA-, TOKUMA-), and Natural High and Comma codes that end in edition letters keep their product number (JOOXCR-720).

### Changed

- CrawlerX 1.9.1: the browser fetch no longer stalls on an IPv6 (AAAA) lookup that some sites' name servers never answer, a content link containing the word "enter" is no longer clicked as an age gate, and every Composer and npm dependency of the package is updated (JOOXCR-727, JOOXCR-522, JOOXCR-717). The browser scripts run on the browser host (192.168.10.19) and are deployed there separately from this release.

### Database migrations

None. Rolling back to v1.1.0-rc.1 (the release running on the nodes today) needs no database change.

## [1.1.0] - 2026-11-25

### Added

- 14 CrawlerX 1.9.0 sources (comma, digitalark, fairway, gentosha, gravidia, hiyoko, idolgakuen, muteki, naturalhigh, silklabo, tma, tokuma, venus, yuira) are registered with their listing seed. They are created **switched off** by `crawler:sync-sources` and are switched on one at a time with `php artisan crawler:source-toggle <slug> on` (JOOXCR-720).
- Product codes for four of them: COMMA VISION numbers lose their edition letter (COMT-070B is COMT-070), Gentosha and Tokuma Shoten books are identified by their ISBN-13 (GENTOSHA-, TOKUMA-) and Gravidia by its product id (GRAVIDIA-), so the catalogue accepts their details (JOOXCR-720).

### Fixed

- Two crawl workers no longer deadlock on the API response cache epoch: it is written after the data transaction commits (JOOXCR-719).
- A restart of Redis or PostgreSQL (connection refused, `LOADING`, shutting down, terminating connection for an administrator command) is no longer reported to Sentry as an application error; the `RedisDown` and `PostgresqlDown` alerts own it (JOOXCR-524).
- The hourly `staging:readiness` run reports its verdict without failing the scheduled run (JOOXCR-519).
- `node:sample` runs as a worker command and every command needs an explicit startup role, so the startup gate no longer refuses it while Elasticsearch is down (JOOXCR-518).
- Horizon workers and the scheduled maintenance commands (`horizon:work`, `horizon:reconcile-workers`, `node:egress-probe`, `alerts:evaluate`, `report:send`, `report:send-daily`, `javmeta:hourly-report`, `reports:field-conflicts`) start without waiting for Elasticsearch; `search:switch-embeddings` is still refused (JOOXCR-715).
- Expected client errors (invalid API key, invalid filter, missing scope) and expected crawl outcomes (not found, gone, soft 404, login required, rate limited by the site) are no longer reported to Sentry as errors (JOOXCR-525).
- The deploy installer keeps the Node 26 apt source instead of resetting it to the Node 24 line (JOOXCR-718).

### Changed

- CrawlerX 1.9.0 (JOOXCR-369).
- Every dependency, container image and pinned GitHub Action is at its latest release: Laravel 13.44.1, Horizon 5.52.0, Sentry Laravel 4.31.0 and the other Composer packages; Node 26.13.1, PHP 8.5.13, Python 3.15.2 with PyTorch 2.15.0 for the embedder; PostgreSQL 18.7, Redis 8.10.3, Elasticsearch 9.5.7 and Prometheus 3.16.0 (agent mode now uses `--agent`) in CI and the monitoring compose (JOOXCR-716). Existing local development data of the old PostgreSQL 17, MongoDB 7 and Elasticsearch 8 stack must be recreated (README).

### Documentation

- A fix is finished only when its Sentry issue is resolved against the release that carries it (`docs/03-operations/release-process.md`, JOOXCR-714).

### Database migrations

None. Rolling back to v1.0.0 needs no database change. The 14 new source rows created by the deploy stay in `sources` after a rollback. A row that an operator switched on stays on: run `php artisan crawler:source-toggle SLUG off --by=NAME` for each such source before rolling back if it must not run. Switching a source off stops its work: jobs already queued for it are not fetched, they stay queued until the source is switched on again and they are still queued after a rollback. If they must be processed before the rollback, switch the source on and let its queue finish first (graceful worker drain, `docs/03-operations/deployment-automation-plan.md` TR-07).

## [1.0.0] - 2026-11-15

### Fixed

- `GET /ui-api/status/summary` no longer exhausts PHP memory: the worker heartbeat index is bounded (1 hour retention, 200 entries, 30 s write interval) and guests no longer receive a `workers` field; the owner receives at most 50 workers (JOOXCR-406).
- Redis `EVAL` argument order in the source request pacer (about 550 failures a day) and Sentry noise from expected crawl outcomes; Sentry events carry `release` and `server_name` (JOOXCR-390).
- PostgreSQL connection exhaustion: idle connections are released after jobs, scheduled tasks and in Horizon supervisor/master/`schedule:work` loops; worker scaling is capped by a connection budget with metrics and an alert (JOOXCR-392).
- SSRF guard classification of DNS answers and a browser DNS health probe (`crawler:dns-ssrf-check`) (JOOXCR-399).
- Login page, search totals, CJK fonts, API key scope requirement, confirmations, contrast, phone layout and 21 more UX defects found by the end-user audit (JOOXCR-394, JOOXCR-403).
- The XCrawler home page (`/app`) showed "Server Error" on production because the unbounded worker index exhausted PHP memory in `status/sources` and `status/summary`; fixed by the bounded index above, which this release deploys (JOOXCR-406).
- The adaptive per-source request gap reacts to timeouts and slow answers (JOOXCR-329); selected SSRF failures are requeued instead of lost (JOOXCR-363); CrawlerX 1.7.1 is adopted (JOOXCR-363).
- Read-heavy API responses are cached with reviewed invalidation and high-memory collection paths are bounded (JOOXCR-436, JOOXCR-435).
- Active API keys are listed first with keyset pagination; deployment smoke keys are cleaned up and become unusable when their deletion fails (JOOXCR-365).
- Library, performer profile and related-movie screens show clear states instead of misleading text (JOOXCR-365, JOOXCR-339, JOOXCR-335).

### Security

- Nine Symfony advisories fixed by updating `symfony/config`, `filesystem`, `http-foundation` and related components to patched 8.1.x releases (JOOXCR-415).

### Changed

- Controllers only call services and all database access goes through repositories (JOOXCR-375, JOOXCR-376); cache keys and fingerprints use SHA-256 instead of MD5/SHA-1 (JOOXCR-384).
- Backup monitoring is opt-in (`backup.monitoring_enabled`, off by default) (JOOXCR-397).
- Per-file coverage gate (85%) covering all console commands, and a 128-row UI inventory with a 36-scenario browser suite.

### Added

- Monitoring: Alertmanager routing to Telegram, exporters and Loki log shipping for every VM (operations only).
- Documentation: database tuning audit, memory-discipline audit, search investigation and ten bug-hunt reports under `docs/03-operations/`.
- A Discover page for browsing, the shared UI kit with tabbed Settings, English and Vietnamese interface text, guest browsing scenarios and a faceted search that keeps the typed query (JOOXCR-337, JOOXCR-367, JOOXCR-410, JOOXCR-385, JOOXCR-407).
- Download links on the movie page for everyone (JOOXCR-408) and node enrollment with an audit trail (JOOXCR-383).

### Database migrations

Five migrations run on deploy (`php artisan migrate`). Four are additive; none removes data. Rolling the code back to the previous tag is safe because the previous release ignores the new tables, columns and index.

| Migration | Change | Rollback |
|---|---|---|
| `2026_11_05_000001_create_node_enrollments` | new table `node_enrollments` | `dropIfExists` (drops the whole table: token hashes and the audit trail of node, role, usage and creator, so export it first if the history matters) |
| `2026_11_06_000002_add_source_circuit_backoff` | two columns on `sources` | `dropColumn` |
| `2026_11_07_000001_create_movie_download_searches` | new table, at most one row per movie | stop the download-search workers first, then `dropIfExists` (loses only search state) |
| `2026_11_09_000001_backfill_api_key_scopes` | sets the full scope list on keys whose scopes were null (the application now fails closed); `api_keys` has hundreds of rows | nothing to undo: null and the full list behave the same in the previous release |
| `2026_11_12_000001_add_api_keys_status_id_index` | index `api_keys_status_id_index` | `dropIndex` |

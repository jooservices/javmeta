# Queue operations

## Topology

`crawl_queue` is the source of truth for crawl work. The feed-pool command claims rows only when the matching Laravel queue has capacity; workers complete the job and update the same crawl row.

The scheduler checks `crawler:feed-pool --scheduled` every five seconds. The
command reads the current `queue.feed_interval_seconds` database setting on
each run, so edits apply without restarting the scheduler. Successful dispatches
update a shared-cache heartbeat; `obs:publish-metrics` exports its age and
warning/critical state while due crawl rows remain pending. Scheduled Artisan
command failures are written to the application log.

```mermaid
flowchart LR
    A[Pending crawl_queue rows] --> B[crawler:feed-pool]
    B -->|database| C[(jobs table)]
    B -->|redis| D[(queues:kind)]
    C --> E[worker-queues.sh]
    D --> F[Laravel Horizon]
    E --> G[Crawl jobs]
    F --> G
    G --> H[Update crawl_queue]
```

Redis is the standard queue connection. Database queue support remains available when `QUEUE_CONNECTION=database` is explicitly selected; its depth check counts rows in the configured `jobs` table that are not reserved and are available now. Redis mode reads `LLEN queues:<name>` through Laravel's Redis connection, so feed-pool backpressure reflects the shared Redis queue rather than the database `jobs` table. Redis keys use `REDIS_PREFIX=javmeta:`; test runs use `javmeta_it:`.

A JavBTC detail without a recognizable product code uses a stable `JAVBTC-DERIVED-<SHA256>` identity from its `/r18/<slug>` path. Recognizable codes from page fields, title or URL path take precedence. A code-less page without a valid detail path still becomes a terminal `parse_failed` row with a plain reason.

## Redis and Horizon configuration

Set these infrastructure values in the private application environment. Queue
worker counts, names, limits, retry/backoff and timeouts live on Cài đặt.
Workspaces projects use the shared Redis service and project indexes generated
by `scripts/docker/shared env-project javmeta --mode live|test|wt:<id>`. Keep
Redis credentials out of tracked files. Use `QUEUE_CONNECTION=database` only
for installations that explicitly retain the database queue.

```dotenv
QUEUE_CONNECTION=redis
REDIS_HOST=<shared Redis host>
REDIS_PORT=6379
REDIS_DB=<project queue index>
REDIS_CACHE_DB=<project cache index>
REDIS_USERNAME=<shared Redis username>
REDIS_PASSWORD=<shared Redis password>
REDIS_PREFIX=javmeta:
HORIZON_PREFIX=javmeta:horizon:
```

Horizon supervises the configured queue-name list from `worker.queue_names`;
only the five crawl kinds map to `crawl_queue` rows and are claimed by the feed
pool. API usage telemetry is sent to `observability` so an OpenObserve request
does not add network latency to API responses. Its `api-observability`
supervisor is separate from the crawl and search supervisors. Each supervisor
uses the database worker count and timeout settings; `queue.retry_after_seconds`
must exceed `queue.worker_timeout`. `horizon:terminate` waits for running jobs
because `fast_termination` is disabled.
On systemd nodes, use `systemctl restart <unit-prefix>-horizon` for an immediate
reload: a clean Horizon exit does not activate the unit's `Restart=on-failure`
policy.

Each Horizon process can hold its own PostgreSQL PDO while a job runs. The
application releases idle PostgreSQL connections between queue jobs and after
scheduled tasks; active transactions remain connected. Worker settings are
guarded by the fleet connection budget, which counts the primary and three
worker nodes. See [PostgreSQL connection budget](postgres-connections.md) for
the calculation, reserve, metrics, and alert.

Movie and performer persistence dispatches a unique job to `search` after the database transaction commits. The crawl worker does not call Elasticsearch or the embedder; Horizon handles indexing with the configured database retry count and backoff. A failed job is recorded by Laravel's configured failed-job store and Horizon. `search.enabled` prevents new indexing jobs from being dispatched; queued jobs also exit without indexing while the switch is off.

On-demand movie link lookups use the separate, lower-priority `download_search` queue. It shares the `search` supervisor so it does not add a PostgreSQL worker pool; saved worker queue lists are normalized to include it.

Shared integration tests use the Workspaces Redis account on the project's own database indexes (`provision-project javmeta --redis`: live and test indexes) and the key prefixes `javmeta:`, `javmeta_test:` and `javmeta_wt<id>:`; the shared Redis service has one root account and no per-project Redis users or ACLs. `docker/ci/integration-shared` verifies the target with `check-project` first.

## Backpressure

API span telemetry uses deterministic sampling based on the trace ID (10% by default) and is enqueued only when the configured observability queue backlog is below `queue.observability_depth_limit` (1,000 by default). Spans are skipped when the queue is full or `QUEUE_CONNECTION=sync`, keeping OpenObserve delivery out of synchronous API requests and bounding telemetry backlog.

`queue.observability_sample_percent` adjusts sampling from 0 to 100. `queue.observability_depth_limit` bounds ready observability jobs.

`queue.depth_limit` is the maximum ready Laravel-job backlog per crawl queue. Before claiming rows, `crawler:feed-pool` compares each queue's ready depth to that limit. A full queue emits the `pool_gated` ops event and leaves its crawl rows pending. When the queue drains, later feed-pool runs claim up to `depth_limit - ready_depth`, bounded by the budget of the run (see
[Fairness between queues and the budget of a run](#fairness-between-queues-and-the-budget-of-a-run)).

The depth check covers ready jobs. Reserved and delayed Redis jobs do not count toward this buffer. The depths of all queues of a lane are read before the first claim of that lane; a Redis depth-query failure stops the command there.

Claiming a crawl row does not increment `attempts`. A worker increments it once when it starts the current claim, and the claim token prevents an older buffered job from starting after that claim has been reclaimed. Stale claims that never started return to their lane with the same attempt count; stale started claims use the same normal-attempt backoff and retry-lane state machine as other transient failures. Existing claimed rows are marked started by the schema migration because the previous schema cannot distinguish buffered jobs from jobs already running.

Each stale claim reclaimed before worker start creates a `queue_reclaimed_without_start` crawl event. The count is reported for the previous five minutes by `javmeta_crawl_events_5m` with `kind=queue_reclaimed_without_start`.

## Listing freshness

`crawler:seed` runs every minute. It requeues each configured page-one movie, performer, or gallery listing after `crawl.fresh_interval_minutes` (default `60`), even when later pages in that listing chain are still pending. The existing queue row is reset in place, and the source's current request gap still delays the next attempt. Listing results continue to enqueue detail pages through the existing queue path; already known detail rows are not reset by this refresh.

## Listing passes

A pass reads a listing from page one through the `next` links. When no page of the chain is open any more, `crawler:seed` removes
the finished page rows and starts the next pass. A pass that found a new item is followed by the next one after
`crawl.loop_pause_seconds` (default `300`). A pass that found nothing, or whose page one failed, is repeated only when page one is
due again after `crawl.fresh_interval_minutes`; with several page ones, the first one that is due starts the pass for all of them. An item is new when its movie, performer or gallery URL was not in `crawl_queue`
for that source.

| Pass | When | Where it ends |
| --- | --- | --- |
| shallow | The last deep pass is younger than `crawl.deep_pass_interval_days` (default 14, counted from its last page) | After `crawl.known_pages_limit` pages in a row (default 3) without a new item, or at the last page |
| deep | Otherwise, and always for a source without stored state | At the last page, or when the site proves to repeat itself |

A deep pass does not stop because its items are known: they may be the part an interrupted pass had already read. It stops only
after at least `crawl.repeated_pages_limit` pages in a row (default 50) without a new item **and** one of these:

- the page has shown exactly the same items and nested listings (or none), or only nested listings this pass had already queued,
  that many times in a row; or
- those pages showed more items than the source has in the queue, plus an allowance of that many pages. A listing that makes
  progress shows each known item once, so more than that is repetition.

A site that invents new item URLs without end is not detected by this rule.

The hourly refresh of page one is always shallow and leaves an open chain alone. When such a pass finds new items and the next page
was already read in this loop, that page is read again, because the new items have pushed older ones onto it.

A deep pass that meets a finished page reads it again when a shallow pass read it last, and ends there when a deep pass did.

### Failed listing pages

A failed page hides every page behind it. `crawler:seed` therefore puts a failed page behind page one back in the normal lane
`crawl.failed_page_retry_hours` (default 6) after its last failure, whatever its error code except `ssrf_blocked`, which keeps its
operator path. The wait doubles after every retry (6, 12, 24, 48, 96 hours). After `crawl.failed_page_retries` (default 5, 0
turns this off) the page stays failed until a deep pass reaches it, which gives it a new set of retries. When a retry succeeds, the
pass goes on from there. Meanwhile the pages in front of it are still read by shallow passes. The ops event
`crawl_listing_page_retry` reports each retry.

### Where the state is kept

The kind of pass, its counters and the page retries live in the shared cache under `crawl:listing-*`; there is no column for them.
A missing entry always reads as a deep pass that has just begun, so clearing the cache costs one deep pass per source and
new page retries, and never skips pages. Keep the cache on deploys (`optimize:clear --except=cache`). The `listing_parsed`,
`gallery_listing_parsed` and `performer_listing_parsed` events carry `new_items`, `pass` (`deep` or `shallow`) and, when a pass
ended before the last page, `ended` (`known_pages` or `repeating_pages`). Listing page counts in the coverage report describe the
current pass only.

A source that sets `skip_codeless_items` (JAVMenu) queues no detail row for a listing item whose movie code is null or empty:
the `JAVC-XXXXXXXX` cards are another kind of page, and their detail request always failed with `normalization_failed`, costing one
source gap each. The listing event then carries `skipped_codeless`, the number skipped on that page. A skipped item is neither new
nor known: it adds nothing to `new_items` or to the known-item counts that end a pass (the event's `items` still counts every card), because it has no queue row to be
known by and counting it would end a pass on pages that merely carry such cards. A page that shows nothing but skipped items is
also not treated as a repeat of the page before, so the pass still follows its next page link. Rows that already exist or failed are left alone.

## Movies stored from a listing page

A source that sets `store_listed_movies` in `config/javmeta_sources.php` stores the movies of a listing page as soon as
the page is finished, because its listing shows every field but the cover and the gallery. AV-Wiki has 195,139 posts at 20 per page and
one request every 4 seconds, so reading each detail page alone takes about 9 days.

- No extra request: the page is one request for the gap and the success count, and `FetchListingJob` stores the movies after it has
  marked the page done and queued the next link, so a killed worker never requests the page again.
- The detail pages stay queued and are never skipped: the later detail page fills the cover, the gallery and the metadata.
- A movie the source already stored (from a detail page or an earlier listing) keeps every value and gets no new row; a card never
  writes a null over a value, and the archived page is not replaced by the card.
- One movie that cannot be stored is reported and counted as `failed`; the others, the page and its next link are not lost.
- The `listed_movies_stored` event carries `new`, `known`, `skipped` (no product code or title) and `failed`.
- A listing and a detail job may store the same new movie or performer at the same time: the movie row is created with
  `createOrFirst` and locked before its first referencing row, and the performer is read after its row is held.
  `tests/Integration/ListedMovieConcurrencyTest.php` runs four processes against each other and requires no failure and no deadlock.

### Which sources may store from a card (JOOXCR-767)

A source gets the flag only when every card of every captured listing fixture drafts a movie with the product code the card
carries, never one derived from a title (`tests/Feature/Crawl/ListedMovieSourcesTest.php`; a card without a code drafts nothing).

- `caribbeancom` (20 cards) and `caribbeancompr` (40 cards): every card drafts. The code is the site's movie id, which is the id of
  the movie page and is the same id the detail page uses, so the detail page completes the stored movie. The cards have a title; the
  date (Caribbeancom only) and the cast (Caribbeancom only) are written when shown and never as a null; a PR movie waits for its
  detail page for date and cast, as every card-stored movie waits for its cover.
- `javmenu` stays off: of 23 cards of `list-censored-page2.html`, 17 are `JAVC-` cards of another kind (no product code). 16 are
  skipped, but `JAVC-KAWOZX22` drafts the invented code `KAWOZX-22` and would store a movie that does not exist.
- `javbus` stays off: the adapter derives the code from the URL and the title and ignores the code shown on the card, so
  `J-99007_2026-09-09` is stored as that code (the card shows `J-99007`), and `INSTV-732` gets the title `/ 2026-09-09`. Both need a
  CrawlerX change first (read the card's own code, and an empty title as none).

JAV Database also sets `listing_items_terminal`: CrawlerX has no detail type for its movie URLs. The listing job stores each card
and creates no movie detail queue row, so the feeder cannot claim one. For this source only, the listing pass uses the store result's
`new` count to decide whether a page found new items. `persistCard` reports a movie as known only after this source has recorded it;
a movie already present from another source is therefore new to JAV Database on its first listing sighting. Other sources continue to
use newly created queue rows for pass counts. Its newest-first listing can stop a shallow pass after three pages with no new source
observations, while the first deep pass continues through the full listing.

The JAV Database listing has about 489,000 movies at 18 per page (about 27,174 pages). At a 7.4 second source gap, one uninterrupted
deep pass needs about 55.7 hours of request pacing (2.3 days), excluding retries and database overhead. At roughly 4,000 pages per day,
the shallow pass can discover newest-first additions continuously; a full catalog sweep is about 6.8 days at that throughput. The
existing integration measurement stores 20 new cards in 3.9 seconds, versus a 180 second worker timeout; JAV Database's 18-card page
is within that observed cost. Memory use is bounded to one page of 18 cards. Failed listing pages use the existing bounded exponential
retry rules and are also reachable again on a later deep pass.

Measured on PostgreSQL (integration stack): a page of 20 new movies stores in about 3.9 s, a page of known movies in 0.17 s.

## Bulk discovery from performer pages

JAV Database and JAVLibrary are too large to read one movie page at a time, and JAVLibrary's new releases listing ends at page 25. A source that sets `performer_movies` in
`config/javmeta_sources.php` finds its movies from the performer pages it already fetches:

| Source | Seeds | What a performer page gives |
|---|---|---|
| `javdatabase` | `/idols/` (2,248 pages in the captured fixture, 18 performers each) | 18 movie cards per page, stored directly; `?ipage=N` (the `further_page_parameter`) is queued as another performer page. The separate newest-first `/movies/` listing is configured below. No movie detail row is queued: CrawlerX cannot read a movie page of this site. |
| `javlibrary` | `star_list.php` and its 26 letters, plus the new releases | The movie listing of the performer (`listing_url`, option "everything (by date)") is queued as a normal listing: 20 movies per page, each queued as a detail page. |

A **card** is stored once per source and only with its own product code, title and URL. It records only the fields it shows, its image goes to
`cover_thumb_url`, and it is never counted as a request, so a page of 18 cards lowers the gap of the source once. When the source already
described the movie, a card only adds the performer. The movie stays at the completeness tier of its fields, and detail pages of other
sources complete it through the normal merge by product code.

Performers crawled before this existed are not fetched again. Run `php artisan crawler:discover-performer-movies [--source=slug]` once after
the upgrade: it reads the stored profiles, makes no request, and can be repeated safely.

Limits: movies without a credited performer are not reached this way, and a performer page is read once, so later movies of a known
performer come from the new releases (JAVLibrary) or not at all (JAV Database). Request rates are unchanged; every rate stays a database
setting (`crawl.source_gap_overrides`). The 27 letter seeds are read again every `crawl.fresh_interval_minutes`, at most 648 requests a day.

## Incomplete movie recrawls

`crawler:recrawl-incomplete` uses the database `crawl.recrawl_days` (7 days by default) and only selects movies below `crawl.recrawl_min_tier` that have a finished detail page in the queue. `crawl.recrawl_max` defaults to 3 consecutive successful recrawls without a newly populated movie field. New movie data resets the count; at the limit, the movie is marked `complete_as_possible` and later recrawl runs skip it.

Use `php artisan crawler:recrawl-stopped` to list stopped movies by code and no-progress rounds. `php artisan crawler:recrawl-stopped --reset` clears the stopped status and counter for all stopped movies so they can be considered by a later recrawl run.

## Deploy and operate

The Compose worker starts `php artisan horizon` when `QUEUE_CONNECTION=redis` (the default); with `QUEUE_CONNECTION=database` it keeps running `crawlerx-fetch-ready worker-queues`. The Redis worker healthcheck uses `php artisan horizon:status`.

Before replacing an application image, run `php artisan horizon:terminate` on the old release. Horizon stops accepting new work and waits for running jobs to finish; `fast_termination` stays disabled. Let the container supervisor start Horizon from the new release, then verify with `php artisan horizon:status`. If a job exceeds the configured timeout, its failure and retry behavior still follows Laravel's queue settings.

The dashboard route is `/horizon`. `HorizonServiceProvider` uses the owner token in the database setting `ui_security.owner_admin_token`, shared with `OwnerAdminGuard`. Keep the app listener private. For browser access, use a trusted loopback-only reverse proxy that injects the header for authenticated operators; do not put the token in the URL. A missing or empty token denies dashboard requests in every environment.

See the [Laravel Horizon documentation](https://laravel.com/docs/13.x/horizon) for the dashboard and worker commands.


## Fairness between queues and the budget of a run

`queue.feed_pool_limit` is a number of rows per minute for the direct lane and, separately, for the browser lane;
`retry.feed_pool_limit` is the same for the retry lane. A feeder run turns it into rows in two steps.

**How many rows a run may dispatch.** A scheduled run pays for the time since the previous run
(`App\Services\Crawl\FeedRunBudget`). With 450 rows per minute, a run 10 seconds after the previous one has 75 rows and a
run 25 seconds after it has 187. A run that is slow, skipped by `withoutOverlapping` or refused by a lock therefore delays its rows
instead of losing them, and the runs together never pass the limit. At most 60 seconds are paid at once, so the first run after a
long stop dispatches one minute of work and the rest of the gap is dropped. The time paid so far is in the shared cache
(`javmeta:crawl:feed-pool:paid-until`); without it a run gets one interval. Time that a run paid for but could not use, because the
sources or the queues had no room, is not carried over. A manual run (`crawler:feed-pool` without `--scheduled`) always gets
one interval, or `--limit` when that is lower, and does not change the account of the scheduled runs.

**Which queue gets them.** The queues of a lane take turns, one row per turn (`App\Services\Crawl\FeedPoolTurns`). A queue that has nothing to
claim or that reaches its depth limit drops out and the others share what is left, so a detail backlog can no longer
keep galleries or performers waiting. Each run starts with the next queue. That matters when a run has fewer rows than queues,
as in the retry lane, and when a source may send only one request per run. All queues of a lane share the request budget and the gap of a source.
The stop reason `global_cap` means that the rows of the run were used up before the queue ran dry.

## Fairness between sources

`CrawlQueueService::claimNext` skips a source that already has `queue.per_source_inflight` (default 4) claimed, unfinished
rows of the same kind, so one source with thousands of older rows cannot fill the worker queue and starve the others.
Parallelism comes from `queue.workers_per_queue` and its lane, queue and node overrides; each source is still limited by its own
throttle gap.

After 3 consecutive `blocked`, `rate_limited` or `challenge` responses, the source circuit pauses claims and jobs for
5 minutes. Repeated opens double the cooldown up to 60 minutes. Successful fetches reset the failure streak and backoff;
expired pauses close automatically so the next due claim resumes without operator action. `javmeta_source_circuit_open`
and `javmeta_source_consecutive_blocks` report the current state by source, and an English notification reports each
transition into the open state.


## Request pacing and adaptive gap

The gap between requests of one source (`sources.gap_seconds_current`, between its min and max) is enforced when the
feed pool hands out work: a source may have at most `floor(queue.pacing_horizon_seconds / gap)` rows waiting (default
horizon 60 seconds), and its jobs are delayed so that they start one gap apart. Rows that are still claimed from an
earlier run count against the budget. The gap adapts to the answers of the site: rate limits, blocks and challenges
double it up to `queue.gap_blocked_max_seconds` (default 600), or the override `max` for an overridden source; timeouts and network errors raise it by half up to the
source maximum; parse and not-found errors, including a page that was fetched fine but failed our own normalization
(`normalization_failed`, `parse_failed`, `normalizer_missing`), do not change it (the detail and performer jobs pass that code to the throttle; parse-drift events and failure alerts are unchanged); every success lowers it by 10 percent of the distance to
its minimum. The current adaptive gap is in `crawler:sources`, the status API and the metric `javmeta_source_gap_seconds`.

`crawl.source_gap_overrides` is a database setting on Cài đặt → Vòng lặp crawl.
It maps source slugs to `{ "min": 20, "default": 30, "max": 60 }`; every value
must be from 0.25 to 600 seconds and satisfy `min <= default <= max`. With an
empty map, source definitions and existing adaptive behavior are unchanged.
`crawler:sync-sources` applies configured overrides to source rows and clamps
their current adaptive value to the override bounds, including persisted
sources that are no longer in the definitions. The feeder uses that effective
adaptive gap for its source budget and job delays. Workers reserve request start
slots in shared Redis so sub-second overrides are kept when same-source jobs
become ready together. Inspect the source definition, override, effective bounds and current adaptive value with
`php artisan crawler:source-gap [slug] [--json]`.

The per-source limit checks of a claim count the claimed rows through the partial index
`crawl_queue_claimed_source_lane_idx` on `(source_slug, claimed_lane)` for claimed rows.

The PostgreSQL claim path also has the partial index
`crawl_queue_pending_kind_id_idx` on `(kind, id)` for pending rows. Its migration
uses `CREATE INDEX CONCURRENTLY IF NOT EXISTS`; a valid index already present is
left in place, and an invalid leftover is dropped concurrently before retry.
The integration test checks its columns, pending predicate, validity and
idempotent repeat. A pinned `EXPLAIN` plan is not stable across environments:
PostgreSQL chooses plans from table size, row distribution and collected
statistics. To inspect a representative plan, run `ANALYZE crawl_queue` and
`EXPLAIN` the production claim predicate on the target database.

## Feed pool diagnostics

The budget records the last feed run; the displayed effective and adaptive gap
columns show the current values.

Feed-pool diagnostics are enabled by default through the database setting
`queue.feed_diagnostics.enabled`. The database setting
`queue.feed_diagnostics.retention_minutes` controls how long minute buckets stay
in Redis (default 120 minutes, minimum 3, maximum 1,440). Each run writes its source
snapshot, per-queue stop reason, run duration and claim candidate count in one
Redis pipeline; Redis TTL removes expired buckets. Instrumentation errors are
ignored by the feed command.

Run `php artisan crawler:feed-diagnostics --minutes=10` to read retained data
over SSH. The command caps its window at the configured retention period. The
per-source table shows the latest budget, started and waiting snapshot in the
window, plus dispatched rows summed over the window, effective default gap,
whether an override is active, and current adaptive gap. Started counts requests
recorded within `queue.pacing_horizon_seconds`; waiting counts claimed rows
without a start time. The budget uses the effective adaptive gap; without an
override, the legacy one-second minimum remains in force. Stop-reason classification matches
the due rows for each queue kind and lane in the claim statement. Reasons are
counted by queue and lane: `exhausted_budget`, `no_due_rows`, `depth`,
`global_cap`, `advisory_lock`, `per_source_inflight` and `interval_not_elapsed`.
`advisory_lock` includes feed or scheduled-interval lock contention;
`interval_not_elapsed` means the scheduled interval is still pending.
Run time is shown as the total for the window. The `claimNext` candidate count
increments when claim selection or a source-gate check finds a row (up to one
per call); it does not estimate rows scanned internally by the database engine.


## Direct, browser and retry lanes

`crawl.lanes_enabled` (Settings UI, default true) separates the five crawl kinds into
`listing`, `detail`, `performer_listing`, `performer_detail`, `gallery` and their
`browser_` counterparts. The five `retry_` queues form a third, always separate
lane. Each lane queue has its own Horizon supervisor; retry workers default to
one process per queue. Search indexes application data rather than fetching a
source; `search` and `observability` keep their existing queues.

The static `queue.browser_sources` list is the default browser lane. The complete
04:00 `crawler:source-health` run also aggregates the preceding 24 hours of
`crawl_fetch_attempts` (excluding skipped attempts). At least 40 attempts and at
least 25% FlareSolverr/Playwright attempts assign a source to browser. The two
thresholds are `crawl.lane_min_attempts` and `crawl.lane_browser_percent`. The
snapshot is stored in `sources.browser_lane`; insufficient or expired history
clears a computed decision. Runtime-escalating sources such as heyzo therefore
join the browser cap after classification without editing the static list.
A first unseen escalation can occur before the next daily classification; pin a
known browser-dependent source immediately when operational evidence requires it.

Manual `crawl.lane_browser_pins` and `crawl.lane_direct_pins` (one slug per line)
override computed/static assignment. If a slug appears in both lists, direct wins;
remove the direct pin to switch it to browser. Current effective lanes appear in
`crawler:sources [--json]`, `/api/v1/status/sources`, MCP crawl status and Crawl &
sources. Settings are database-backed and Vietnamese-labelled in Cài đặt.

`queue.workers_per_queue`, `worker.direct_workers_per_queue` and
`worker.browser_workers_per_queue` control workers; queue and node overrides
take precedence. A `worker@hostname` override applies only when both the node
role and hostname match. Horizon reads the database layout at startup, and the
per-node `horizon:reconcile-workers` timer checks for changes every minute. A
worker-count-only change is sent to each live supervisor through Horizon's
in-process `Scale` command: the master stays running, no deployment is needed,
and every queue keeps at least one worker. Scale-down signals only the excess
worker processes; Laravel finishes their running job before they exit. Keep
`worker.stop_grace_seconds` at least as large as `queue.worker_timeout` so a
worker has time to finish its longest permitted job. Stable per-node jitter and
a fleet lock serialize changes across nodes; after a scale-down, the lock stays
held through the configured grace window. A node waits at least ten minutes
between changes. The command logs applied counts; `obs:publish-metrics`
publishes observed counts as `javmeta_horizon_workers{queue,node}`. Changes to
queue names or other Horizon options that cannot be safely scaled in place are
reported as `restart-required` and need an operator-managed Horizon restart.

## Priority in the direct lane

The direct (non-browser) lane has three priority levels, served by the same workers in this order: **high**, **normal**, **low**.
Inside a level rows keep the order of the queue. The level is computed when a row is claimed (`App\Services\Crawl\CrawlPriority`), so a
change of a rule applies to rows that are already queued, and no row, migration or worker pool is added.

| Level | Which rows |
|---|---|
| high | Rows of a source listed in `queue.priority_high_sources` |
| low | Rows of a source listed in `queue.priority_low_sources`; recrawls of movies that already exist while `queue.priority_recrawl_is_low` is on (the default) and the source is not high |
| normal | Every other row: new work of any other source |

`queue.priority_cap_high`, `queue.priority_cap_normal` and `queue.priority_cap_low` limit how many rows of a level may be claimed and
unfinished at the same time (0 is no limit, the default). A level at its cap gives way to the next level until one of its rows
finishes. A cap only limits unfinished claims of that level; it does not reserve workers and does not guarantee that another
level is served, because a level that finishes each row before the next claim never reaches its cap. Only claims of the direct
lane count. All six are database settings on Cài đặt → Hàng đợi.

With the default settings the only change is that recrawls run after new work; the request rate is not touched: the per-source
pacing, the gaps and the in-flight limits still decide how many requests go out. The browser lane and the delayed retry lane ignore
priority. `javmeta_crawl_queue_priority_depth{priority,state}` shows, per level, the rows that are due (`due`) and those that are
claimed and unfinished (`claimed`); only the direct lane is counted.

A source that is enabled but has no due work is not necessarily broken; [idle sources](idle-sources.md) records, with numbers and a date, which cause applies to each one that was investigated.

## Delayed retry lane

The normal lane gets up to `crawl.max_attempts` attempts per URL. Transient
failures return to `pending` with the configured `crawl.retry_backoff_seconds`
(default 60, 300 and 1,800 seconds); a `Retry-After` hint is respected. When a
row advances to a retry round, its delay is the greater of the configured round
delay and the response's `Retry-After` value. Once the normal attempts are
exhausted, the row enters `retry_pending`, round 1, and is not eligible for a
normal or browser claim. The retry lane waits the configured round delay
(default 1,800 seconds, then 7,200, then 21,600), uses
`retry.attempts_per_round` attempts (default 3), then advances a round or marks
the row permanently `failed` after `retry.max_rounds` (default 3). The final
`error_code`, `last_error` and `last_failed_at` remain on the row.

| Error codes | Retry decision |
| --- | --- |
| `blocked`, `challenge` | Retryable; normal backoff first, then retry rounds. |
| `rate_limited`, `timeout`, `network`, `worker_failed`, `worker_lost` | Retry only when the fetch result is marked retryable. |
| `soft404`, `not_found`, `gone`, `parse_failed`, `normalization_failed`, `normalizer_missing`, `unsupported_url`, `ambiguous_url`, `adapter_not_found`, `auth_required`, `ssrf_blocked`, `unknown`, `unknown_source`, `legacy_unclassified` | Terminal; do not retry automatically or by the generic requeue path, except [listing pages](#failed-listing-pages). `ssrf_blocked` has a separate historical operator path below. |

`retry.feed_pool_limit` (default 5 jobs per minute) and
`retry.pacing_horizon_seconds` (60 seconds) are independent from direct/browser
budgets. Retry pacing multiplies each source gap by `retry.pacing_gap_multiplier`
(default 2), reserves request starts in a separate lane key, and caps retry
inflight work with `retry.per_source_inflight` (default 1). It cannot consume the
normal lane's dispatch budget. A pacing wait longer than
`queue.worker_timeout - timeouts.fetch_service_timeout_seconds - 1` releases the
claim without reserving the Redis start slot; the feed pool can claim the row
again after the existing source gap has shortened. Retry queue depth defaults to
10 jobs per queue.

The database setting `retry.fetch_profile` is empty by default. Optional fields
are `flaresolverr_url`, `playwright_url`, `http_proxy_url`, `egress_label` and
ordered `preferred_methods`. This lets an operator route retry fetches through
different browser endpoints or a proxy and identify the egress in metrics without
deploying. Endpoint URLs must not include credentials, query strings or
fragments. Empty profile values use the normal fetch endpoints and method
planning.

Use `php artisan crawler:retry-list [--source=slug] [--round=1]` to inspect
retry rows, `php artisan crawler:retry-requeue <id>` or
`php artisan crawler:retry-requeue --source=slug` to requeue terminal transient
failures, and `php artisan crawler:retry-import --dry-run` before importing old
failures. The import only considers transient `failed` rows older than the first
retry delay and processes them in `retry.import_slice_size` slices (default 100);
run without `--dry-run` only after reviewing the count. For `network` and
`rate_limited`, both import and manual requeue require the stored `retryable`
flag to be true. Older rows have no such flag and are skipped rather than
assuming retryability. Other retryable-code handling is unchanged. The import
never changes recent rows or terminal parse/SSRF/gone errors. Run `php artisan crawler:retry-stats
[--source=slug]` over SSH to read pending counts and cumulative successes and
permanent failures by retry round and egress label. `javmeta_retry_pending`,
`javmeta_retry_success_total` and `javmeta_retry_failed_permanent_total` report
recovery and egress labels; see [telemetry](telemetry.md#metrics). The regular
`javmeta_crawl_queue_depth{status=retry_pending}` gauge also includes this work.

### Historical SSRF failures (operator path)

After the CrawlerX SSRF guard fix has been deployed, preview failed SSRF rows with
`php artisan crawler:retry-requeue --ssrf-blocked [--source=slug] [--batch-size=100]`.
The command defaults to a dry run. It validates a supplied source against the
configured sources and reports eligible and requeued counts only; it never prints
row URLs or failure details. The batch size must be from 1 through 500. Rows are
selected in ascending ID order, and one invocation processes at most that batch
size. Apply only after reviewing the preview by adding `--apply`; the update
rechecks that each selected row is still `failed`, still has `ssrf_blocked`, and
still matches the source filter. It retains the error code, failure message and
failure timestamp. Subsequent runs exclude rows already moved to `retry_pending`.

Deploy the CrawlerX guard fix and this operator path as separate reviewed changes,
with the guard fix deployed first. Running the command against production is a
separate production change and requires its own approval; development, review and
deployment of this code do not authorize that execution. Disable the path by
rolling back the operator-path deployment before use. The automatic SSRF retry
policy and existing generic requeue command remain unchanged.

## Learned fetch method order

CrawlerX keeps each source manifest's method chain unless a source and normalized
request host have enough recent evidence to prefer a different browser method.
The shared Laravel cache stores separate Playwright-family and FlareSolverr
success/failure windows with a TTL. Defaults use the last 10 Playwright outcomes,
switch after 8 failures when FlareSolverr has succeeded in its recent window,
keep that preference for 6 hours, and probe Playwright on every 10th request.
The history expires after one day. If the configured failure threshold exceeds
the window size, the effective threshold is capped at the window size. These
values are database settings on Cài đặt.

While preferred, FlareSolverr moves ahead of the first Playwright method and all
other methods keep their manifest order. Probe requests use the manifest order;
a successful Playwright probe restores that order immediately, and an expired
preference gets another probe on the next request. The probe reuses the current
crawl job. It does not enqueue another request, and the existing source gap and
`SourceThrottle` continue to pace each source.

Cheap methods (`http`, `curl_impersonate`) are learned the same way in their own
window, with the same size, threshold, preference TTL and probe interval. When
the cheap methods fail at least the threshold of the last window and FlareSolverr
has succeeded in its window, the cheap methods move to the end of the chain (they
stay as a last resort, so a FlareSolverr outage still falls back to them) and the
chain goes straight to FlareSolverr. Every 10th request uses the manifest order
again as a probe; any successful cheap attempt clears the preference at once.
A source where a cheap method mostly works, or where FlareSolverr does not rescue
the failures, keeps the manifest order, so the shared FlareSolverr service only
receives sources that need it.

`timeouts.playwright_seconds` (25 seconds by default) limits the Playwright
handler's browser-service request independently of the overall fetch deadline.
The browser-services config endpoint publishes the lower of this cap and
`browser.playwright_request_timeout_ms` as `playwright_request_ms`, so the remote
service can stop work and release its slot. The timeout also releases the worker
to continue the same CrawlerX chain, including FlareSolverr when the chain still
has budget.
If a saved worker setting is invalid or the settings store cannot be read, the
reconciler logs the problem and leaves the running layout unchanged.

### Worker count canary (staging or test only)

1. Choose a non-production worker node and one queue with a small test backlog.
   Record the current count in Horizon or from the
   `javmeta_horizon_workers{queue,node}` metric.
2. In Cài đặt, set `worker.node_overrides` for that exact `worker@hostname` and
   set only the target queue to a different count. Keep the value between 1 and
   32. This scopes the canary to that node and queue.
3. Wait for the next per-node timer. Allow the remaining configured cooldown,
   then the node's jitter delay and one timer interval. A peer holding the fleet
   lock can extend the wait until its grace window or lock TTL expires. Check the
   Horizon process count, metric and `Horizon worker counts reconciled.` log
   entry. Confirm the Horizon master PID did not change and other nodes retain
   their previous counts.
4. Restore the original node override or remove the canary entry, then verify
   the queue returns to its recorded count. Do not use this procedure on a
   production node.

Each lane gets its own feed-pool dispatch budget (the
`--limit`/`queue.feed_pool_limit` value per lane), so a full direct backlog cannot
consume the browser dispatch budget. Queue depth limits are independent:
`queue.depth_limit` and `queue.browser_depth_limit`. Pacing and per-source
inflight limits remain shared across the source's work. `queue.browser_inflight`
is a fleet-wide claimed-row cap across every browser source and crawl kind,
including computed runtime-escalating sources and legacy claims on old queues.
PostgreSQL serializes claim transactions with an advisory transaction lock so
concurrent feeders cannot oversubscribe that cap.
Claims retain their original lane even after a source is pinned or reclassified
as direct, so existing browser work still consumes the cap. Legacy claims without
a lane are included through source classification. A separate PostgreSQL session
lock covers the complete depth-check/dispatch cycle; competing feeders skip the
run until the active feeder releases it. The database-mode worker also consumes
all five browser queues using the same database worker layout. Migrated
`worker.queue_names` values retain configured queue names; the normal default
includes search and observability queues.

### Two-node rollout and rollback

1. Pause the scheduler's feed-pool invocation and allow existing workers to finish
   active jobs. Keep only one scheduler in the fleet.
2. Apply the additive `sources.browser_lane` and `crawl_queue.claimed_lane` migrations on the scheduler node.
   Install the release on both nodes; refresh config caches, then gracefully
   restart Horizon on worker nodes first, followed by the scheduler node. Verify
   all direct and browser supervisors are running before resuming dispatch.
3. Resume the scheduler. Run the existing complete `crawler:source-health` check
   to seed classification now, or wait for 04:00; static/manual assignment works
   immediately. Check source lanes, queue depths and Horizon wait metrics.
4. Existing queued jobs retain their original queue name and claim token. Both
   queue sets remain supervised. No queue payloads or claimed rows are rewritten.
   Stale unstarted claims return to pending without spending an attempt; a new
   claim token makes a delayed old job a no-op. Started rows retain the existing
   stale timeout/retry policy. Never manually duplicate or flush queued jobs.
5. To disable splitting, set `crawl.lanes_enabled=false` in Cài đặt. New claims
   use old queue names; leave browser supervisors running until all old browser
   ready/delayed/reserved jobs drain. Pause dispatch and drain both sets before
   reverting code; keep the additive column until all new code has stopped.

Additional worker-only nodes use the same two worker-count variables and queue
supervisors. Browser-service capacity remains shared across the whole fleet;
increasing worker nodes does not increase that capacity.

### Product-code recovery (JOOXCR-283)

The rejection was in javmeta's `SiteCodeCanonicalizer` / `NormalizedCode`, not a
CrawlerX parse failure: JavBTC's specialized normalizer reports `parse_failed`
when no DVD code is found. CrawlerX already supplies a title and external ID.
No CrawlerX dependency update is needed for this fix.

Code rules (existing recognizable DVD codes keep their current identity):

| Source | Product identity |
| --- | --- |
| ffjav | Preserve `10musume-052425_01` as `10MUSUME-052425_01`; both the date and sequence belong to the identity. |
| 141jav | Accept the single-letter product number `C2897`, displayed as `C-2897`. |
| tokyohot | Keep numeric/N IDs unchanged; scene products use the **entire** slug, e.g. `TOKYOHOT-SLUG-JAPANESE_INVASION_2_AMERICA_SC4`. Never use `Sc4` alone: different movies share scene numbers. |
| javbtc | Prefer a recognizable product number from page fields, title or URL. |

Only these four sources may fall back to `<SOURCE>-DERIVED-<SHA256>` when no
product candidate is usable. The path must match `/r18/<slug>` for javbtc,
`/torrent/<slug>` for ffjav/141jav, or `/product/<slug>` for tokyohot.
SHA256 covers the complete case-sensitive URL path
without a trailing slash; query parameters, fragments and host aliases do not
change it. For these path-based sources, query parameters and fragments are
also excluded from product-code extraction, including typed codes inferred
by CrawlerX from tracking parameters. Other sources keep their query-ID rules.
The reserved source namespace prevents cross-source collisions.
Titles never enter the hash. Re-crawling the same page updates its existing
movie through the indexed `code_normalized` identity. Missing titles still fail.
Other sources retain their previous rejection behavior.

After the fix has been reviewed and deployed by the operator, inspect the
recovery scope first (these commands were **not** run against production):

```bash
php artisan crawler:requeue-product-codes --dry-run
php artisan crawler:requeue-product-codes
```

The command prints counts separately for javbtc, ffjav, tokyohot and 141jav.
Only failed **detail** rows with `parse_failed` or `normalization_failed` are
reset to pending; attempts, errors, timestamps and worker claims are cleared.
This is an error-code recovery scope: it also retries unrelated parse failures
and missing-title normalization failures with those same error codes; those
may fail again if their page problem remains. The dry-run reports all of them.
Other sources, error codes, active rows and completed rows are untouched.
Repeated execution is safe because pending rows no longer match. It changes
queue state only; the existing scheduler performs the actual crawl.

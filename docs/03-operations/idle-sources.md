# Enabled sources that do no work

To see for every enabled source whether it is exhausted or only not fully crawled, run `php artisan crawler:coverage-report` (see
[crawl coverage](#crawl-coverage)).

An enabled source that has no due work costs a slot and can hide a defect. Each finding below says which of the three possible
causes applies, with the numbers it rests on and the date it was measured. The numbers are historical evidence of that day: queue
rows, circuit state and gaps change, so check the current state of the source before diagnosing a new idle period.

The three causes: **discovery is broken** (the listing pages are not found or not crawled), **the site is exhausted** (everything it
offers is already crawled), or **the schedule or the gap is wrong** (work exists but is not due or is paced too slowly).

## eporner (JOOXCR-326), measured 2026-11-28

**Cause: none of the three. The source is a one-URL gallery sample by design and has nothing to discover.**

| Measure | Value | Where |
|---|---|---|
| Enabled | yes | `sources.enabled` |
| Last success | 2026-10-23 22:09:45 UTC, 36 days before the measurement | `sources.last_success_at` |
| Queue rows ever created | 1 (kind `gallery`, status `done`, due 2026-10-23 22:08:09 UTC) | `crawl_queue` |
| Listing rows (pages discovered and crawled) | 0 | `crawl_queue` |
| Rows pending or due | 0 | `crawl_queue` |
| Fetch attempts recorded | 0 | `crawl_fetch_attempts` |
| Circuit | closed, 0 consecutive failures | `sources` |
| Gap | 7.5 s current, 8 s default, 4 to 60 s allowed | `sources` |

What the code says:

- `config/javmeta_sources.php` gives eporner one `gallery_urls` entry and no listing URL. `crawler:seed` queues that one gallery
  (`SeedCommandTest::test_seed_enqueues_gallery_for_eporner`).
- The CrawlerX eporner adapter declares only the `gallery` capability, and its one default target is a paused `gallery_sample`
  that is not paginated. There is no listing type that could find more galleries.

Why each cause is ruled out:

- *Discovery broken:* there is no discovery to break; the adapter has no listing capability and javmeta has no listing URL for it.
- *Site exhausted:* the site was never crawled beyond one sample gallery, so nothing says it is exhausted.
- *Schedule or gap wrong:* the gap is the normal 8 s default and the circuit is closed; the one row that exists was served on time.

What it would take to make the source produce work: a listing (and detail) capability in the CrawlerX eporner adapter and a
listing URL here, which is a CrawlerX change with its own ticket. Until then the source can stay enabled without effect or be
switched off in Cài đặt; that choice belongs to the owner. The staleness watchdog and the staging readiness check already name
it as a source that is not due under its cycle.

## Crawl coverage

`php artisan crawler:coverage-report [--source=slug]` prints, for each enabled source: the listing pages found and crawled, the detail rows
pending and done, the days the open rows take, how long ago the source last stored a new movie, and a verdict. The same figures are published to OpenObserve as
`javmeta_crawl_coverage_*` (see [telemetry](telemetry.md)). They come from the queue and the catalog; nothing is stored for them.

**Days to complete** is the open rows of every kind (pending, retry pending, claimed) divided by the pages the source read successfully in
the last 24 hours (`crawl_stats_hourly.ok`). All kinds count because they share the request gap of the source. It is `unknown` when rows are
open and nothing was read in those hours. It covers the pages found so far: while lists still lead to new pages it is a lower bound that
grows with discovery, so read it once the listing and performer rows are mostly done.

A movie is **new for the source that stored it first**: the source of its earliest `movie_sources` row. The time is the exact first sighting
of the movie (`movies.first_seen_at`), looked back over `queue.coverage_exhausted_after_days` days (default 7). The hourly statistics are not used:
their per-source movie count is empty, so they cannot say which source found a movie.

| Verdict | When |
|---|---|
| `not_fully_crawled` | A listing page or a detail row is still pending, retry pending or claimed, or the source stored a new movie within those days. |
| `exhausted` | Nothing is pending, at least one listing page was crawled, and the source stored no new movie in those days. |
| `unknown` | No listing page was crawled yet, so the figures prove nothing either way. |

Detail rows that failed for good are not counted as pending: they are failures, not work left. "Nothing is pending" is a snapshot, so a
source between two cycles can look exhausted for one run; read the verdict together with the last new item. The report does not act on its
result; it only says where more crawl capacity may help.

How much of each site's whole catalogue that is, is a different question: see [catalogue coverage](catalog-coverage.md).

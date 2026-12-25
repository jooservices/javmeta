# API response cache

Read-heavy API responses use a bounded server-side response cache. The cache covers movie and performer lists and facets, catalog responses, suggestions, status summaries, and movie detail. Owner UI requests and API-key requests are isolated by principal; API-key identity and sorted scopes are part of the fingerprint. The retired UI bridge and its guest cache path have been removed. API responses remain `private, no-store`; CDN caching of API routes is disabled.

The rules below are those of the `/api/v1` routes. The `/api/v2` routes read the search tables (`rm_*`) and have their own cache, described in the next section.

## Whole-catalogue answers of `/api/v2`

`Services/Api/V2/Discovery/ReadCache` keeps the shared answers of `/api/v2` in the default cache store under `api-v2:*`. Two groups do not expire between requests but are replaced by the read-model refresh:

- the facets without any filter: `movies/facets` and `performers/facets` (unknown parameters such as `lang` and empty filters count as no filter; every filtered request is counted live);
- the eight catalogue lists behind `catalogs/{kind}`, `catalogs/{kind}/index` and `catalogs/{kind}/{slug}`.

`xcrawler:read-models:refresh` computes them again right after it has swapped the tables (`CatalogueWarmer`), so visitors never run the cold query. They read the previous answer until the new one is stored. These answers do not depend on `ResponseCacheEpoch`: they are derived from the `rm_*` tables only, which a crawler write does not change, so rotating with every write would only empty the cache for nothing.

- **Staleness.** An answer is as old as the last refresh: up to 20 minutes, plus the time the refresh takes. During the seconds between the table swap and the warming, a facet count can differ from the total of a list, which reads the table directly. The `crawled_days` and age counts are relative to the moment of the warming; when the catalogue does not change, the refresh leaves the answers alone, so they can be up to 6 hours behind the clock.
- **Cold cache.** After `cache:clear` or an eviction the first request builds the answer under a lock and the other requests wait for it up to 20 seconds, so the database runs the query once. A caller that waited longer computes its own answer.
- **Refresh stopped or failed.** Entries live 8 hours, then the first visitor builds them again. When the warming fails, the command fails with the message and the previous answers stay.
- **Cache store down.** The database answers every request, as without a cache. Every cache call of a request (first read, lock, second read under the lock, write, lock release) is guarded on its own: when only caching fails the computed answer is returned and the query runs once for that request; an exception of the query itself reaches the caller unchanged.
- **Refresh and its fence.** The refresh fails when the cache refuses an answer (a failed or refused write), so the command does not record the rebuild as complete. Before it stores, the refresh sets a new generation token (`api-v2:<key>:generation`). A builder reads the token before it computes and checks it before it stores; if a refresh ran meanwhile (the refresh stops waiting for a slow builder after 20 seconds) the older builder still answers its own caller but stores nothing, so it cannot overwrite the refreshed answer.
- **Retry after a failed rebuild.** The command forgets its "built from" marker when a rebuild starts and stores it only after the tables and the warming both succeeded, so a failed `--force` run, or a failed warming, is repeated by the next ordinary run.

To force new answers, run `xcrawler:read-models:refresh --force`. Changing the shape of a cached answer needs a new key in `CatalogueService` or `CatalogEntries`, because entries survive a deployment.

## Settings and limits

`api.response_cache.enabled` disables response-cache reads and writes without changing endpoint behavior. The Settings page also exposes a TTL for each endpoint class:

| Class | Default TTL |
| --- | ---: |
| Lists | 5 seconds |
| Facets | 30 seconds |
| Catalog | 30 minutes |
| Suggestions | 10 seconds |
| Status | 5 seconds |
| Movie detail | 60 seconds |

The cache uses 64 fixed slots per class, stores only JSON `200` responses, and rejects bodies larger than 128 KiB. Query values are normalized from an endpoint-specific allowlist while the complete raw query is included in the fingerprint, so invalid and unknown values cannot reuse a valid response. Oversized/unsupported query shapes bypass caching. A slot records and verifies its complete fingerprint, so a collision causes eviction and a miss rather than returning another response. A Redis lock prevents concurrent rebuilds for a slot; while a rebuild is in progress, a still-valid stale entry can be served for up to 10 seconds. A cold request that cannot acquire the lock returns `503` with `Retry-After: 1` instead of starting a duplicate build.

At the configured limits there are at most 6 × 64 = 384 response slots. The raw response-body ceiling is 384 × 128 KiB = 48 MiB. Redis serialization, keys, fingerprints, and allocator overhead can raise the working set; allow approximately 96 MiB for this cache. Metrics use a separate fixed set of counters and do not add request-derived keys.

## Invalidation and failure behavior

Movie and performer persistence, gallery and identity reconciliation, title-failure updates, and sample-dataset load/wipe paths rotate `javmeta:api-response:epoch:v2` inside their database transaction. The epoch is stored as a UUID in the existing database cache table, not in Redis, using the primary database connection; its primary-key lookup avoids scanning domain tables and stays in the data transaction. It is part of each fingerprint, so writes invalidate all response classes without scanning or deleting Redis keys. The epoch row expires after one year; response entries expire in seconds or minutes, long before a generation could be reused. A failed epoch write rolls back the associated data transaction.

Redis is an optimization. A response-cache read, lock, write, or metric failure bypasses response caching and computes the endpoint response. Rate limiting fails closed with `503` and `Retry-After: 1` if its cache backend is unavailable. Oversized or uncacheable responses also return normally. API usage logging and API-key authentication continue to run on every API request. Performance facets use 64 fixed slots and skip caching when the serialized entry exceeds 128 KiB; status summaries have no second in-process cache, so the API response TTL controls their freshness.

API responses may include an ETag for conditional requests. Do not add `public`, `s-maxage`, or other shared-cache headers to these routes.

Do not enable edge caching for the retired UI bridge paths. Disabling `api.response_cache.enabled` stops server-side cache reuse; purge any edge cache separately if an immediate purge is needed.

There are no database migrations. Rollback is to disable `api.response_cache.enabled` (and remove the Cloudflare rule if it was separately enabled); old Redis entries expire automatically.

### Rollback when the epoch write itself fails

The epoch is stored in the database-backed `api-response-epoch` cache store and rotated inside the data transaction on purpose: a write whose invalidation cannot be recorded must not commit, otherwise cached responses would keep serving stale data. Disabling `api.response_cache.enabled` stops cache reads and writes but does **not** stop persistence from rotating the epoch, so it does not help when that store cannot be written (the cache table is missing or locked, or its connection is down). In that case movie, performer and gallery writes fail until one of these is done:

1. Restore the `cache` table or its database connection (the store uses the application database; check migrations and the connection first).
2. If it cannot be restored quickly, roll back to the previous release. The change adds no schema, so the previous release runs on the same database and simply ignores the epoch key.

After either step, confirm that a crawl writes a movie again and keep `api.response_cache.enabled` off until the epoch store is healthy.

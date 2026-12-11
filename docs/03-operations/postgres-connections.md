# PostgreSQL worker connections

## Measurement and decision (JOOXCR-372)

The available Prometheus measurement covers 14 days, which includes the ticket's
one-week observation window. Across the `xcrawler` database, PostgreSQL had 52.8
client backends on average, p50 52, p95 55, and maximum 67. Idle backends averaged
51.4 (97%); active averaged 1.3, p95 3, maximum 17. Idle-in-transaction was 0
on average and reached 2. On the latest node snapshot, node `.20` had 18 idle and
1 active connection; `.21` and `.22` each had 17 idle connections. The role limit
is now 200 and the server `max_connections` is 300. At the 14-day maximum, usage
was 33.5% of the current role limit. The ticket's 2026-11-03 level of 55–59
connections would be 27.5–29.5% of the current role limit at the same count.

PostgreSQL sessions had an empty `application_name`, so historical sessions
cannot be assigned to a queue. `HorizonWorkerLayout` gives the configured
per-queue worker distribution used as the queue attribution estimate: five
direct crawl queues at one worker each; five browser queues at two each; five
retry queues at one each; `search` (also consumes `download_search`) at one; and
`observability` at one. This is 22 configured worker slots per node. These are
configured slots, not measured queue-owned PostgreSQL sessions. The supplied
current node snapshot is about 17 idle worker connections per node; it does not
include a per-queue idle/active history. Do not present the layout estimate as
historical per-queue measurement.

Decision: retain PostgreSQL connections during active queue work and release
them after a worker has been idle for 30 seconds. The healthy dependency loop
listener returns `null`, allowing the later connection listener to run. A job
completion resets the idle timer, so a busy worker does not reconnect for every
job. No production deployment or post-change production measurement is part of
this change.

PgBouncer transaction pooling is rejected. `CrawlQueueRepository` holds a
session advisory lock with `pg_try_advisory_lock(282)` and releases it with
`pg_advisory_unlock`; `ReadModelRefresher` does the same with its read-model lock.
Transaction pooling could route the unlock to a different server session. The
existing connection recycling approach needs no extra service or failure
point.

There were about 78,000 fetch jobs per day and about 51 workers. If every job
opened one PostgreSQL connection, that would be about 1,529 opens per worker per
day. Using 3–5 ms as an illustrative value for the reported few-millisecond
connection setup gives 234–390 seconds of aggregate setup time per day, or
about 4.6–7.6 seconds per worker per day. This is an upper-bound estimate, not a
measured connection-open count. The 30-second idle guard avoids that churn for
busy queues while reclaiming connections from quiet queues.

### Precondition: Redis for the queue and the cache

The idle release runs in the queue loop before the worker asks for its next job. It assumes the
queue and the cache stores are Redis, as on the production nodes (`QUEUE_CONNECTION=redis`,
`CACHE_STORE=redis`). With `CACHE_STORE=database` the worker reads the paused-queue state from
PostgreSQL in every loop, which reopens the connection that was just released and keeps it open
during the empty-queue sleep. That combination is not supported for workers.

## Alert and Command Center

The `postgres_connections` alert counts client sessions whose `usename` is
`current_user` and compares that count with 60% of that role's `rolconnlimit` by
default. If `rolconnlimit` is `-1`, the threshold uses PostgreSQL
`max_connections`. The role limit is cached for five minutes. The alert fires
when the count is greater than the computed threshold.

`alerts.pg_connections_max_percent` is the default 60% threshold. The legacy
`alerts.pg_connections_max` setting is optional and unset by default; when an
operator explicitly sets it, that absolute count overrides the percentage
setting. Clear the legacy override to return to percentage behavior. The
Command Center's Infrastructure view shows the current role connection count,
role limit, and utilization percentage alongside the server-wide connection
gauge. `/metrics` also exposes role count, limit, and utilization gauges when
PostgreSQL is available.

## Read-only checks

Run these queries against the application database before and after a rollout.
The first query reports the application role count by node and idle/active
state; the role name and node addresses are runtime values, not hard-coded
configuration.

```sql
SELECT client_addr, state, COUNT(*) AS connections
FROM pg_stat_activity
WHERE backend_type = 'client backend'
  AND usename = current_user
GROUP BY client_addr, state
ORDER BY client_addr, state;
```

Read the applicable role limit and fallback server limit with:

```sql
SELECT current_user AS role_name,
       rolconnlimit AS role_limit,
       current_setting('max_connections')::integer AS server_limit
FROM pg_roles
WHERE rolname = current_user;
```

PostgreSQL does not record queue ownership for the existing sessions. Use the
configured supervisor distribution above for per-queue capacity estimates;
collect per-queue measurements only after a source of queue attribution is
available.

## Rollback

Set `JAVMETA_POSTGRES_DISCONNECT_IDLE_SECONDS=0` for the worker processes and
restart those workers through the normal deployment procedure. This disables
queue-loop connection recycling while leaving the dependency pause behavior
intact. Read the same grouped `pg_stat_activity` query before and after the
rollback; compare the application role's total and its idle/active counts by
`client_addr`. Restore the setting to `30` to re-enable recycling, and restart the
workers again: they keep the value they loaded at start (`config/javmeta_queues.php`),
so changing the environment alone leaves recycling disabled. Do not change
the PostgreSQL role limit or server settings as part of this rollback.

The implementation does not use a pooler, change prepared-statement behavior,
or move advisory locks between sessions. Queue integration coverage verifies
that the worker loop reaches the connection-release listener and that the
released backend PID is absent from `pg_stat_activity`.

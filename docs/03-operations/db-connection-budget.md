# PostgreSQL connection budget for Horizon workers

This runbook explains how the application fits each node's Horizon worker
layout within the PostgreSQL connection budget, how to inspect the live values,
and how to change or roll back worker counts.

## Budget inputs and required ladder

The role connection limit is read by
`App\Services\Observability\PostgresConnectionUsage::currentRoleLimit()` from
PostgreSQL using `SELECT rolconnlimit ... WHERE rolname = current_user`. When
the role limit is `-1`, the method uses PostgreSQL `max_connections` instead.
The result is cached for 300 seconds. The configured
`javmeta_queues.postgres_connection_budget.role_limit` is only a fallback when
PostgreSQL cannot be queried.

The reserve comes from `javmeta_queues.postgres_connection_budget.reserve` and
is set per node in `shared/.env` with
`JAVMETA_POSTGRES_CONNECTION_RESERVE`. The connection alert threshold is
`javmeta_alerts.pg_connections_max_percent` per cent of the role limit.
`javmeta_alerts.pg_connections_max`, when set, is an absolute emergency
override and takes precedence over the percentage.

The worker process ceiling must always be below the alert threshold, which
must be below the PostgreSQL role limit:

```text
worker process ceiling < alert threshold < role limit
```

For this release's production values, the ladder is `170 < 180 < 200`. The
repository values are guarded by
`tests/Unit/Services/Workers/ConnectionBudgetInvariantTest.php`. Read the live
values on a node with:

```bash
php artisan tinker --execute='dump(app(\App\Services\Workers\PostgresConnectionBudget::class)->summary(0));'
```

The summary includes `role_limit`, `role_limit_source`, `budget_limit`, and
`process_ceiling`. The `0` supplies the configured-worker-count argument; it
does not change those budget fields.

## When the configured layout exceeds the budget

`WorkerLayoutBudgetFitter` shrinks an oversized layout to the per-node process
ceiling. It keeps at least one process for each supervisor and never assigns a
supervisor more processes than configured. It distributes remaining slots by
the largest remainder; equal remainders are ordered by queue name.

If the ceiling cannot fit one process per supervisor, application startup is
refused with an `InvalidArgumentException` naming the ceiling and supervisor
count. That budget is a misconfiguration and must fail loudly; the application
does not silently substitute a code-default layout. A fitting condition is
logged at most once per node and layout per hour. The gauges
`javmeta_worker_processes_configured` and
`javmeta_worker_processes_fitted` report the configured and fitted process
counts.

## Change worker counts without a deploy

Change `queue.workers_per_queue` in Settings for the default count. The
browser and retry equivalents are `worker.browser_workers_per_queue` and
`worker.retry_workers_per_queue`. Each node's `horizon:reconcile-workers`
timer runs every minute and applies supported count changes to the running
supervisors.

On a node, sum the `--max-processes` values of its running Horizon supervisor
processes with:

```bash
pgrep -af 'artisan horizon:supervisor' | awk '{for (i = 1; i <= NF; i++) if ($i ~ /^--max-processes=/) {split($i, value, "="); total += value[2]}} END {print total + 0}'
```

Count current PostgreSQL client connections for the application role with:

```sql
SELECT COUNT(*) AS connections
FROM pg_stat_activity
WHERE backend_type = 'client backend'
  AND usename = current_user;
```

## Rollback

First lower `queue.workers_per_queue` in Settings. This needs no deploy and
takes effect within one minute through `horizon:reconcile-workers`.

If the code itself is at fault, deploy the previous tag with
`deploy/production.sh --ref <previous tag> --start-scheduler` on the primary.
On worker nodes, run the same command without `--start-scheduler`. This release
contains no database migration, so rollback is code only.

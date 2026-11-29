# Native install and deploy wizard

Run `deploy/production.sh` or `deploy/install.sh` on the selected Ubuntu
24.04+ node. Both prompt for missing answers by default. Dry-run is the
default: no network calls, files, packages or units change until `--apply`.
`deploy/staging.sh` is the unattended wrapper. No branch, repository or target
is implied by any entry point.

## Inputs

Defaults are declared in [../manifest.json](../manifest.json). Priority is CLI,
private answers JSON, environment, interactive input over defaults. `--ref` is
required (branch, tag or full SHA). The private config must be an owned regular
0600 file, never committed. `--non-interactive` lists every missing required
answer. Secrets use hidden prompts, the private config or environment; never
argv. `--set KEY=VALUE` rejects secret fields.

```bash
bash deploy/install.sh --help
bash deploy/production.sh                                       # interactive preview
bash deploy/production.sh --apply                               # interactive install
bash deploy/install.sh --config /private/node.json --non-interactive        # preview
bash deploy/install.sh --config /private/node.json --non-interactive --apply # install
bash deploy/production.sh --config /private/node.json --ref "$REF" --apply
bash deploy/staging.sh staging --config /private/node.json --ref "$REF" --apply
```

The config is a flat JSON object of strings. Supply `REPO_URL`, `REF`,
`TARGET_DIR`, `SERVICE_USER`, `NODE_ROLE`, `OWNER_EMAIL`, plus required service
fields from the manifest. `UNIT_PREFIX`, `FPM_UNIT`, `NGINX_UNIT`, node name and
release root are operator inputs. The private credentials file defaults to
`<TARGET_DIR>/shared/<APP_NAME>-credentials.txt`; set `CREDENTIALS_FILE` to
the operator’s `~/<APP_NAME>-credentials.txt` (an absolute writable private path) when desired.

Existing shared env keys are preserved. Explicit changes require per-key
confirmation, or `--replace-existing` unattended. APP_KEY is generated once.
The env is 0640, owned by the service user. Do not share the credentials file:
on first install it contains the collected credentials and generated owner
password, mode 0600. The owner command output is captured privately and
shredded, never logged. Later releases preserve the existing owner account and
password instead of rotating them.

## Services and validation

| Service | Check |
| --- | --- |
| PostgreSQL | PDO authentication, `psql SHOW timezone`, require UTC/Etc/UTC |
| MongoDB | PHP driver ping; build URI with percent-encoded user/password and authSource |
| Redis | ACL AUTH, SET/GET in the prefix, denial outside it |
| Elasticsearch | HTTP(S) and API-key (TLS verified for HTTPS) `_security/_authenticate`; optional CA file |
| OpenObserve | Authenticated test ingest into the selected org/log stream |
| FlareSolverr | HTTP sessions list, require `status=ok` |
| Playwright | HTTP health endpoint |
| Embedder, Ollama | Optional HTTP health/API check |
| Sentry | Optional DSN and authenticated client report |

Interactive failures show a redacted reason and re-ask; unattended failures
abort before clone. A non-UTC PostgreSQL session blocks deployment: UTC strings
otherwise break stale-claim reclaim. The wizard offers a separate admin prompt
to `ALTER DATABASE ... SET timezone TO 'UTC'`, then reconnects to verify. Admin
credentials live only in a subshell and are never written to env/config/logs.
`DB_SSLMODE` defaults to `require`. The Elasticsearch CA can be installed into
OS trust with `INSTALL_CA=1`; this requires sudo and cannot be combined with
`--skip-os-install`.

`CRAWLERX_PLAYWRIGHT_SCRIPT` is always resolved under
`<TARGET_DIR>/current/vendor/jooservices/crawlerx/scripts/playwright-fetch.mjs`.
Never use a Docker image path for a native node. Worker counts are read from the
database settings registry; legacy worker-count env lines are retained only
long enough for `settings:import-env` to migrate their current effective values.

## Installer and release sequence

The existing idempotent `node/install-node.sh` checks Ubuntu, installs the
manifest-selected prerequisites and renders templates. It creates storage,
service account and embedder venv; validates nginx (primary only), sudoers and
Composer checksum. It never starts application units. Bootstrap Bash/sudo/jq
before invoking the wizard. `--skip-os-install` skips OS/package changes.

The release engine locks the target, checks that env has not changed during
input, checks a fresh custom-format PostgreSQL backup and restore attestation,
clones/fetches the exact selected ref, and checks out a detached commit into
`releases/<UTC timestamp>-<sha7>-<process id>`. Optional exact-commit CI check
names come from `CI_CHECKS`; enable with `--ci-check 'Job A,Job B'` and
`CI_REPOSITORY`. `--skip-ci-check` skips this optional gate.

It then links shared env/storage, runs Composer `--no-dev
--classmap-authoritative` and UI render smoke, then checks `health:startup` on
the staged release before stopping any existing role units. After that gate
passes, it quiesces role units, migrates forward, initializes registered
database settings through SettingsService, imports env settings, runs
`es:setup` **before crawl**, syncs sources, creates the owner on first install,
clears config/routes/views without flushing Redis, and swaps `current`
atomically. A failed primary check leaves the running units and current release
untouched. Initial settings include
`domains.ui_host`,
`domains.command_center_host`, `search.movies_index`, `search.performers_index`,
`search.embedder_url`, `ai.ollama_url`, `media.api_url` and
`observability.openobserve_enabled`; saved UI choices remain authoritative.

`--skip-backup-check` explicitly bypasses the backup gate with a loud warning.
It does not make migrations reversible. Preserve PostgreSQL and Mongo backups
and review forward compatibility before each release.

Matching units are enabled/restarted, including the per-node Horizon reconcile
timer and worker node-sample timer; the primary scheduler samples its own node.
Scheduler starts last **only** when `--start-scheduler` is supplied.
`--no-start` installs without unit actions or
claiming process readiness; `--no-systemd` prints actions without calling
systemctl. Horizon, scheduler and embedder units run the startup health check
in `ExecStartPre` and restart on failure. Normal starts wait with a bounded
timeout for application readiness.
Every step reports duration and verification; raw command output is suppressed
to avoid leaking secrets. Failure restores the old symlink/env and restarts old
units; first-install failure stops role units. Database migrations/settings are
not rolled back automatically. Failed releases remain for private inspection.
The Horizon and scheduler units use `Restart=on-failure`, so clean exits from
`horizon:terminate` or `schedule:work` do not restart them automatically; use
`systemctl restart <unit-prefix>-horizon` or
`systemctl restart <unit-prefix>-scheduler` for maintenance reloads.

The installed per-node `*-horizon-reconcile.service` runs
`node:egress-probe` in `ExecStartPost` after worker reconciliation. The same
unit template is synchronized for primary and worker roles, so every Horizon
node refreshes its own cached WAN IP without starting another scheduler. The
probe is application telemetry; the optional node_exporter textfile probe is
independent.

## Adding a worker node

Use a new target/service account/node name with `--role worker`. Horizon, the
Horizon reconcile timer, node-sample timer, embedder and node exporter are enabled. Nginx and
scheduler remain installed but disabled and blocked by a systemd condition
drop-in. Workers never run migrations or shared setup and never rotate the
owner; copy the primary shared env to `<TARGET_DIR>/shared/.env` before adding
the worker, or supply its existing APP_KEY and matching service answers. A
worker refuses a missing APP_KEY. Point
`media.api_url` at the primary API. Shared service answers must select the same
application databases/indexes but the appropriate scoped Redis prefix.

Only **one scheduler** may run across the fleet. The periodic report also uses
`onOneServer` and a per-slot cache lock. Stop the old scheduler before
deliberately starting the new one with `--start-scheduler` on a primary node.
The PostgreSQL application role's connection limit defaults to **120** through
`JAVMETA_POSTGRES_ROLE_CONNECTION_LIMIT`; the shared `max_connections` remains
**150**. The application reserves 30 role slots for non-Horizon clients, so
configured Horizon demand is capped at 90 by default. Keep the role limit and
primary/worker node counts aligned with the live deployment. See
[`docs/03-operations/postgres-connections.md`](../../docs/03-operations/postgres-connections.md)
for the calculation and metrics. Browser capacity on vm-tools is **global**,
not per worker; adding nodes does not add browser capacity.

## Local verification

Run shell regressions and the disposable local install twice. Never point this
proof at production. Use the existing shared runtime/services, `--skip-os-install
--no-systemd --no-start`, a local file repository and a local commit SHA.
External browser service reachability and full started-process readiness require
separate operator verification when those services are available.

### WSL verification evidence (2026-11-01)

The wizard completed a real first install (13s) and repeat install (11s) in a
throwaway `wizard279_wt279` namespace on the shared local services, using HTTP
Elasticsearch with a namespace-only API key and prefix-restricted Redis ACL.
Both runs used `--skip-os-install --no-systemd --no-start --skip-backup-check`.
Composer, migrations, settings import, ES setup and owner creation completed.
The repeat preserved env and owner credentials byte-for-byte; credentials were
0600 and neither run printed secrets. Browser checks were read-only health/session
checks; no crawl, production access, OS installation or process start was tested.

Host inputs accept exact DNS names (including localhost); wildcard and underscore
catch-all names are rejected before rendering. Mongo authSource defaults to the
selected database, and supplied URI TLS/replica-set options survive credential
encoding. Redis/cache/Horizon defaults match the bundled lowercase `xcrawler:`
ACL; custom namespaces must supply their matching prefixes.

`--ci-check` requires nonempty check names and repository, including after sudo
handoff. `--validate-only --apply` performs probes without OS installation or unit
configuration. `--no-systemd --apply` requires `--no-start`, so simulated unit
status cannot count as readiness. Started deployments verify active units,
Horizon supervisors and (only when explicitly started) scheduler heartbeat,
without requiring crawl data or backup history from a fresh installation.

## Adopting a hand-built node

Running the wizard on a node that already has a `shared/.env`:

- The existing env is read line by line at the first `=`, so a value that ends in `=` (the base64 padding of `APP_KEY`) is kept exactly.
- An optional service whose settings are already in the env (Sentry, Telegram, the legacy tokens, Ollama, the embedder) stays enabled, so its settings are kept or imported into the database. An answers file or `SERVICE_<NAME>_ENABLED=0` that names the service decides otherwise.
- With `--skip-os-install` (or `INSTALL_NODE=0`) the service account's sudoers is still written, by `node/install-sudoers.sh`, in the operator's privileged phase before the hand-off. The file allows only complete `systemctl` commands on this node's own units.
- Before anything is changed the service account's privileges are checked (`sudo -n -l`). When a grant is missing the wizard stops with the first command it may not run. The unit refresh (`refresh-units.sh`) is still run through `sudo` by the service account; until its grant is decided (see `docs/03-operations/bug-hunt/ops.md`, BH-ops-010) a hand-built node deploys with `--no-systemd --no-start --apply` and the units are refreshed by the operator.

## Parity validation

`deploy/install.sh --validate-only --target DIR --service-user USER --role primary|worker [--set UNIT_PREFIX=P] [--set UI_HOST=H] [--set CC_HOST=H] [--set GATEKEEPER_ADDRESS=IP] [--set PHP_BINARY=P] [--probe] [--json]` compares this node with what the wizard builds and changes nothing. It prints a table `CHECK | EXPECTED | ACTUAL | STATUS` (`OK`, `DIFF`, `SKIP`, `UNKNOWN`) for:

| Group | Checks |
|---|---|
| users | the service account exists, `www-data` is in its group |
| directories | the target, `releases`, `shared` and the storage folders: owner, group and mode |
| units | every systemd unit against its rendered template |
| sudoers | the service account's sudoers against the generated file |
| pools | the PHP-FPM pool and the nginx site against their templates (primary), nginx enabled link |
| ES CA trust | the installed CA, only when Elasticsearch is HTTPS with verification |
| scheduler drop-in | the worker-role drop-in on a worker, none on a primary |
| env keys | every required key (and `APP_KEY`) is in `shared/.env`; names only, values are never printed |
| release layout | `current` into `releases/`, `current/.env` to `shared/.env`, env mode 640 |
| DB timezone, Redis ACL | with `--probe` only: `SHOW TimeZone` is UTC, `ACL WHOAMI` is the env user (credentials travel in the environment of the probe, never in arguments) |

Exit codes: `0` every check matches, `1` at least one difference, `2` usage error, `3` a check could not be decided (the same value is `UNKNOWN`). `deploy/parity.sh` is the script behind it and can be run alone.

`deploy/fleet.sh validate --fleet FILE [--host NAME]... [--probe] [--json]` does this for every host of a private fleet file over SSH. The fleet file is JSON, must not be readable by group or others, and lists `hosts[]` with `name`, `ssh` (`user@host`), `role`, `target`, `service_user` and optionally `unit_prefix`, `ui_host`, `cc_host`, `gatekeeper`, `php_binary`, `embedder_bind`, `embedder_port` (the values the wizard rendered the units from; the manifest defaults apply when absent). A host entry that parity would refuse is a usage error (exit 2), not an unreachable host. The parity script is streamed to the host, run from a temporary directory that is removed afterwards, and the report comes back as JSON. Exit codes: as above, plus `4` when a host could not be reached.

## The vmtools role (browser host)

`deploy/vmtools.sh --crawlerx DIR [--apply] [--user NAME] [--max-concurrency N] [--with-embedder] [--prefix DIR] [--json]` builds the browser host (vm-tools): FlareSolverr (version and SHA-256 pinned in `deploy/vmtools/vmtools.json`), the CrawlerX Playwright fetch server (the scripts, `package.json` and `package-lock.json` of the CrawlerX package in the release, `npm ci --omit=dev`, Chromium), the node exporter textfile directory, the 45-minute browser watchdog with its 5-minute timer and the egress probe with its 2-minute timer. `DIR` is the CrawlerX package of a release (`vendor/jooservices/crawlerx`).

- Dry run by default (`WOULD:` lines); `--apply` needs root. Each step prints `OK` when the host already matches and `CHANGED` when it was written, so a second run reports `changed=0` and touches neither systemd nor a service. A changed unit reloads systemd; new FlareSolverr or fetch server files restart only that service.
- `--prefix DIR` installs into a disposable namespace (no root, no systemd, `UNIT:` lines instead of `systemctl`), which is how the role is tested.
- `--with-embedder` also installs the shared embedding service (`docs/03-operations/embedder-service.md`): the `embedder` account, the code under `/opt/embedder/app`, the virtual environment, and `embedder.service`; new code restarts the embedder alone.
- FlareSolverr is replaced only when the downloaded archive matches its checksum; on a mismatch the run stops and the installed FlareSolverr stays as it was (directories and packages of earlier steps may already exist).
- The browser, the modules and Chromium are installed as the service account, so the services find them. A hand-built `crawlerx-fetch.service` is stopped and kept aside as `crawlerx-fetch.service.retired-<time>` before `playwright.service` takes its name as an alias. A changed unit, a new FlareSolverr or new fetch server files restart that service, and a restart that is due survives a failed run (`/var/lib/xcrawler-vmtools/pending-*`).
- The playwright unit keeps the `crawlerx-fetch.service` alias used by the earlier hand-built host.

## Fleet rolling deploy

`deploy/fleet.sh deploy --fleet FILE --ref REF [--apply] [--host NAME]... [--tolerance PERCENT] [--minutes M] [--settle SECONDS] [--json]` releases a ref host by host, in the order of the fleet file (put the canary first). `REF` is a branch, a tag or a full commit. Without `--apply` it only prints the plan and makes no connection.

For each host:

1. `node-ops.sh baseline` reads this node's successful fetch attempts of the last `--minutes` (default 5). A baseline that cannot be read stops the host before anything is installed (`undecided`).
2. `node-ops.sh mark` records the release that runs now as the one a rollback returns to (`shared/previous-release`). A rollback never guesses it from the newest directory, because a failed release stays on disk.
3. The release step runs on the host: a fresh clone of `REF` from the host's `repo_url` and `deploy/install.sh --non-interactive --config <answers> --ref REF --apply <install_flags>`; `answers` is the private answers file that stays on the host. The installer restores the previous release itself when it fails. A host may carry its own `deploy_command` instead (it receives `$REF`); fleet cannot know what such a command changed, so after a failed `deploy_command` look at the host.
4. After `--settle` seconds (default 120) the gates run on the host: `staging:readiness`, `health:startup` (web and worker for a primary, worker for a worker), Horizon running, and the throughput of the same window at least `100 - --tolerance` percent (default 50, rounded up) of the baseline. They use the host's own `php_binary` when the fleet file names one.
5. A failed gate rolls that host back and the rollout stops; later hosts are `skipped`. The rollback takes the installer's deploy lock (it is refused while a deploy runs), switches `current` to the recorded release, and restarts the host's units (the `fpm_unit`, `nginx_unit` and `exporter_unit` of the fleet entry when they are not the defaults) and a scheduler that is running. A gate that cannot be decided stops the rollout without rolling back.

`--tolerance`, `--minutes` and `--settle` are plain decimal numbers (no leading zero).

Exit codes: `0` every host deployed, `1` a release step or a gate failed (the host was rolled back, the rollout stopped), `2` usage error, `3` a gate or the baseline could not be decided, `4` a host could not be reached, `5` a rollback failed (look at the host). When several outcomes happen, the most urgent is kept: `5`, then `4`, then `1`, then `3`. `--json` prints the report: `{ref, stopped_at, hosts: [{name, state, detail, gates}]}` with the states `planned`, `deployed`, `rolled_back`, `rollback_failed`, `deploy_failed`, `undecided`, `unreachable`, `skipped`.

`fleet.sh rollback --fleet FILE --host NAME... [--apply]` returns the named hosts to the release recorded before their last deploy (always explicit hosts; a plan without `--apply`). `fleet.sh status --fleet FILE [--host NAME]... [--json]` reads the current and the recorded earlier release of each host without changing anything.

Until the sudo grant of `refresh-units.sh` is decided (BH-ops-010), a host whose service account cannot refresh its units is not ready for an unattended rollout: with `--no-systemd --no-start` the installer switches `current` but starts nothing, so the gates would test the old processes. Refresh and restart such a host by hand (or leave it out of the fleet deploy) until the grant exists.

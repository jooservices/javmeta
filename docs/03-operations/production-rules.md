# Production rules

Owner decision 2026-12-10. These rules apply to every node that runs JavMeta (XCrawler): production, and staging where it exists.

## 1. Nothing on production is switched off on its own

A component of production is **never switched off, removed or left out of a deployment** by an engineer or an AI on their own initiative.
Turning a component off needs the owner's explicit approval, written in the Jira ticket of the change, and a date on which it is turned on again
or a statement that it stays off for good. "It is noisy", "it is not needed here" and "the install did not ask for it" are not approvals.

Why: on 2026-11-25 a deployment silently dropped the Sentry DSN from the production env, Sentry received nothing from the three nodes for
15 days and nobody noticed (JOOXCR-742).

## 2. Mandatory components

| Component | Where | What it means |
|---|---|---|
| Sentry is mandatory on every node | `JAVMETA_SENTRY_DSN` and `SENTRY_ENVIRONMENT` in `shared/.env` | Production reports to the Sentry project `xcrawler` with `SENTRY_ENVIRONMENT=production`. Staging reports to its own project with the suffix, `xcrawler_staging`, with `SENTRY_ENVIRONMENT=staging`. Two environments never share a project. |

More components are added to this table by a ticket the owner approves.

## 3. What enforces the rules

| Gate | Behaviour |
|---|---|
| `deploy/manifest.json` | The service `sentry` is `mandatory`: the installer turns it on, refuses `SERVICE_SENTRY_ENABLED=0`, and stops before it changes anything when `JAVMETA_SENTRY_DSN` is empty (`Missing answers: JAVMETA_SENTRY_DSN`). |
| Installer log | A line `SKIP: <service> disabled by operator` for a mandatory component is a stop sign: the deploy is not finished until the component is back. |
| `staging:readiness` and `javmeta:smoke` | The `sentry` check **fails** (it is not skipped) when the DSN is empty on any node whose `APP_ENV` is not `local` or `testing`; with a DSN it sends a test event and checks that it was delivered. |
| After every deploy | Run `php artisan javmeta:sentry-test` and `php artisan staging:readiness` on each node and read `[PASS] sentry`. |

## 4. Changing the list

Open a ticket with the component, the reason, the owner's approval and the gate that will check it, change this file and the gate in one pull request.

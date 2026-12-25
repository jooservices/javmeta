#!/usr/bin/env bash
# All network, package and service commands are stubs; Git uses a local fixture.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/install-test.XXXXXX")"
trap 'result=$?; if (( result )); then cat "$fixture/log" >&2; fi; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/install.sh"
if bash "$script" --non-interactive > "$fixture/log" 2>&1; then fail 'missing answers accepted'; fi
grep -q 'REF' "$fixture/log" || fail 'missing REF diagnostic'
grep -q 'REPO_URL' "$fixture/log" || fail 'missing repository diagnostic'
mkdir -p "$fixture/bin" "$fixture/repo/storage"
export CALLS="$fixture/calls"
cat > "$fixture/bin/stub" <<'STUB'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >> "$CALLS"
if [[ "${0##*/}" == php && "$*" == *probe.php* ]]; then
  if [[ "${FAIL_STEP:-}" == validation ]]; then exit 1; fi
  if [[ "${FAIL_STEP:-}" == timezone ]]; then echo "Database timezone MUST be UTC"; exit 1; fi
  if [[ "${FAIL_STEP:-}" == retry && ! -e "$CALLS.retry" ]]; then touch "$CALLS.retry"; exit 1; fi
fi
if [[ "${0##*/}" == php && "$*" == *health:startup* ]]; then
  shared_env=absent
  [[ ! -e "$PWD/../../shared/.env" ]] || shared_env=present
  printf 'health-env=%s shared-env=%s command=%s\n' "$(readlink .env)" "$shared_env" "$*" >> "$CALLS"
  if [[ "${FAIL_STEP:-}" == startup || ( "${FAIL_STEP:-}" == startup-scheduler && "$*" == *'--role=scheduler'* ) ]]; then exit 1; fi
fi
if [[ "${0##*/}" == php && "$*" == *random_bytes* ]]; then echo generated-private-key; fi
if [[ "${0##*/}" == php && ( "$*" == *rawurlencode* || "$*" == *mongo-uri.php* ) ]]; then echo mongodb://fixture.invalid/fixture; fi
if [[ "${0##*/}" == php && "$*" == *operations:make-super-admin* ]]; then echo private-owner-password; fi
if [[ "${0##*/}" == id && "$*" == '-un' ]]; then
  if [[ "${SERVICE_CONTEXT:-0}" == 1 ]]; then echo "$SERVICE_USER"
  elif [[ "${OPERATOR_CONTEXT:-0}" == 1 ]]; then echo fixture-operator
  else echo fixture-user; fi
  exit 0
fi
if [[ "${0##*/}" == php && "$*" == *staging:readiness* ]]; then echo 'Staging is READY'; fi
if [[ "${0##*/}" == php && "$*" == *readiness.php* && "${FAIL_STEP:-}" == horizon ]]; then exit 1; fi
if [[ "${0##*/}" == php && "$*" == *readiness.php* && "$*" == *' 1' && "${FAIL_STEP:-}" == scheduler ]]; then exit 1; fi
if [[ "${0##*/}" == php && "$*" == *migrate* && "${FAIL_STEP:-}" == migrate ]]; then exit 1; fi
if [[ "${0##*/}" == php && "$*" == *staging:readiness* && "${FAIL_STEP:-}" == readiness ]]; then exit 1; fi
if [[ "${0##*/}" == sudo ]]; then
  if [[ "${EXECUTE_HANDOFF:-0}" == 1 && " $* " == *' -u '* ]]; then
    while (( $# )); do
      [[ "$1" == -- ]] && { shift; break; }
      shift
    done
    SERVICE_CONTEXT=1 "$@"
    exit $?
  fi
  if [[ "${VALIDATE_SUDOERS:-0}" == 1 && " $* " == *' -l '* ]]; then
    sudo_args=("$@")
    while (( ${#sudo_args[@]} )) && [[ "${sudo_args[0]}" != -l ]]; do sudo_args=("${sudo_args[@]:1}"); done
    sudo_args=("${sudo_args[@]:1}")
    requested="${sudo_args[*]}"
    rendered="$(bash "$SUDOERS_RENDERER" --print)"
    grant="$SERVICE_USER ALL=(root) NOPASSWD: $requested"
    if grep -Fqx "$grant" <<< "$rendered"; then
      printf 'sudoers-allowed %s\n' "$requested" >> "$CALLS"
    else
      printf 'sudoers-denied %s\n' "$requested" >> "$CALLS"
      printf 'AC2: privilege check requested a command missing from rendered sudoers: %s\n' "$requested" >&2
      exit 1
    fi
  fi
  if [[ "${FAIL_STEP:-}" == restart && "$*" == *restart* ]]; then exit 1; fi
  if [[ "${FAIL_STEP:-}" == privileges && "$*" == *' -l '* ]]; then exit 1; fi
fi
if [[ "${0##*/}" == curl && "${FAIL_STEP:-}" == readiness ]]; then exit 1; fi
if [[ "${0##*/}" == npm && "${FAIL_STEP:-}" == ui ]]; then exit 1; fi
if [[ "${0##*/}" == php && "${FAIL_STEP:-}" == import && "$*" == *settings:import-env* ]]; then exit 1; fi
if [[ "${0##*/}" == php && "${FAIL_STEP:-}" == observability-import && "$*" == *observability:import* ]]; then
  printf 'simulated OpenObserve unreachable\n' >&2
  exit 1
fi
if [[ "${0##*/}" == php && "${FAIL_STEP:-}" == worker-bootstrap && "$*" == *settings:assert-worker-bootstrap* ]]; then exit 1; fi
if [[ "${0##*/}" == pg_restore ]]; then printf ';     dbname: fixture\n'; fi
STUB
chmod +x "$fixture/bin/stub"
for tool in php composer node npm sudo pg_restore psql curl id; do ln -s stub "$fixture/bin/$tool"; done
export PATH="$fixture/bin:$PATH"
export SUDOERS_RENDERER="$root/deploy/production/node/install-sudoers.sh"
git init -q -b candidate "$fixture/repo"
git -C "$fixture/repo" config user.name test
git -C "$fixture/repo" config user.email test@example.test
mkdir -p "$fixture/repo/ui"
touch "$fixture/repo/artisan" "$fixture/repo/storage/.gitkeep" "$fixture/repo/ui/.keep"
git -C "$fixture/repo" add .
git -C "$fixture/repo" -c core.hooksPath=/dev/null commit -qm 'test: Fixture'
git -C "$fixture/repo" tag v-test
sha="$(git -C "$fixture/repo" rev-parse HEAD)"
# Populate all required fields; optional integrations remain disabled.
jq --arg repo "$fixture/repo" --arg target "$fixture/node" --arg user "$(id -un 2>/dev/null || id -u)" --arg php "$fixture/bin/php" '
  [.options[], .services[].fields[]] | map({key:.key,value:(if .secret then "private-test-value" elif .key == "CREDENTIALS_FILE" then ($target+".credentials") elif .default != "" then .default else "fixture" end)}) | from_entries
  | .REPO_URL=$repo | .TARGET_DIR=$target | .SERVICE_USER="fixture-user" | .DB_DATABASE="fixture" | .REF="candidate"
  | .APP_URL="https://fixture.invalid" | .DB_HOST="fixture.invalid" | .MONGO_URI="mongodb://fixture.invalid/fixture" | .PHP_BINARY=$php
  | .JAVMETA_UI_LOGIN_REQUIRED="false"
  | .APP_KEY="" | .CI_CHECKS="" | .INSTALL_NODE="0" | .READINESS_TIMEOUT="3" | .BACKUP_FILE=($target+".dump") | .BACKUP_RESTORE_VERIFIED="1"' "$root/deploy/manifest.json" > "$fixture/answers.json"
chmod 600 "$fixture/answers.json"
rm -f "$CALLS"
printf backup > "$fixture/node.dump"

# AC2: every privilege probe must be present in the service user's rendered sudoers.
test_ac2_privilege_check_matches_rendered_sudoers() {
  cat > "$fixture/ac2-check.sh" <<'CHECK'
root="$TEST_REPO_ROOT"
source "$root/deploy/lib/install.sh"
no_systemd=0
start_scheduler=1
declare -A answers=()
answers[SERVICE_USER]="$SERVICE_USER"
answers[NODE_ROLE]="$NODE_ROLE"
answers[UNIT_PREFIX]="$UNIT_PREFIX"
answers[EXPORTER_UNIT]="$EXPORTER_UNIT"
answers[NGINX_UNIT]="$NGINX_UNIT"
answers[FPM_UNIT]="$FPM_UNIT"
role_units
check_service_privileges
CHECK
  : > "$CALLS"
  if ! TEST_REPO_ROOT="$root" VALIDATE_SUDOERS=1 \
    SERVICE_USER="$(jq -r '.SERVICE_USER' "$fixture/answers.json")" \
    NODE_ROLE="$(jq -r '.NODE_ROLE' "$fixture/answers.json")" \
    UNIT_PREFIX="$(jq -r '.UNIT_PREFIX' "$fixture/answers.json")" \
    EXPORTER_UNIT="$(jq -r '.EXPORTER_UNIT' "$fixture/answers.json")" \
    NGINX_UNIT="$(jq -r '.NGINX_UNIT' "$fixture/answers.json")" \
    FPM_UNIT="$(jq -r '.FPM_UNIT' "$fixture/answers.json")" \
    bash "$fixture/ac2-check.sh" > "$fixture/log" 2>&1; then
    cat "$fixture/log" >&2
    fail 'AC2: privilege check requested a command missing from rendered sudoers'
  fi
  check_count="$(grep -c '^sudo -n -l ' "$CALLS" || true)"
  allowed_count="$(grep -c '^sudoers-allowed ' "$CALLS" || true)"
  [[ "$check_count" -gt 0 && "$allowed_count" == "$check_count" ]] || fail 'AC2: not every privilege check matched a rendered sudoers command'
  ! grep -q '^sudoers-denied ' "$CALLS" || fail 'AC2: a privilege check was not allowed by rendered sudoers'
}

# AC1: the operator refreshes matching units before hand-off, then the service account restarts them.
test_ac1_apply_refreshes_as_operator_and_restarts_units() {
  local target="$fixture/operator-node" prefix exporter fpm nginx refresh_line handoff_line
  jq --arg target "$target" \
    '.TARGET_DIR=$target | .BACKUP_FILE=($target+".dump") | .SERVICE_USER="svc-other"' \
    "$fixture/answers.json" > "$fixture/operator-answers.json"
  chmod 600 "$fixture/operator-answers.json"
  printf backup > "$target.dump"
  prefix="$(jq -r '.UNIT_PREFIX' "$fixture/operator-answers.json")"
  exporter="$(jq -r '.EXPORTER_UNIT' "$fixture/operator-answers.json")"
  fpm="$(jq -r '.FPM_UNIT' "$fixture/operator-answers.json")"
  nginx="$(jq -r '.NGINX_UNIT' "$fixture/operator-answers.json")"
  : > "$CALLS"
  if ! OPERATOR_CONTEXT=1 EXECUTE_HANDOFF=1 VALIDATE_SUDOERS=1 \
    bash "$script" --non-interactive --config "$fixture/operator-answers.json" \
      --skip-os-install --ref v-test --start-scheduler --apply > "$fixture/log" 2>&1; then
    cat "$fixture/log" >&2
    fail 'AC1: systemd apply did not pass privilege checks and complete'
  fi
  refresh_line="$(grep -n 'refresh-units.sh' "$CALLS" | grep -v ' -n -l ' | head -1 | cut -d: -f1 || true)"
  handoff_line="$(grep -n 'sudo .* -u svc-other -- bash ' "$CALLS" | head -1 | cut -d: -f1 || true)"
  [[ -n "$refresh_line" && -n "$handoff_line" ]] || fail 'AC1: refresh or service-account hand-off was omitted'
  (( refresh_line < handoff_line )) || fail 'AC1: systemd units were not refreshed before the service-account hand-off'
  grep -q '^sudoers-allowed /usr/bin/systemctl restart ' "$CALLS" || fail 'AC1: service-account privilege check did not pass'
  for unit in "$prefix-embedder" "$prefix-horizon" "$exporter" "$fpm" "$nginx"; do
    grep -Fqx "sudo -n /usr/bin/systemctl restart $unit" "$CALLS" || fail "AC1: systemctl did not restart $unit"
  done
  grep -Fqx "sudo -n /usr/bin/systemctl start $prefix-scheduler" "$CALLS" || fail 'AC1: requested scheduler was not started'
  ! grep -q '^sudo -n -l bash .*refresh-units.sh$' "$CALLS" || fail 'AC1: privilege check still requested refresh-units.sh'
}

# AC1: a deployment that holds the target lock keeps its unit files; a second one is rejected before any refresh.
test_ac1_refresh_is_rejected_while_another_deployment_holds_the_lock() {
  local target="$fixture/locked-node" holder
  jq --arg target "$target" \
    '.TARGET_DIR=$target | .BACKUP_FILE=($target+".dump") | .SERVICE_USER="svc-other"' \
    "$fixture/answers.json" > "$fixture/locked-answers.json"
  chmod 600 "$fixture/locked-answers.json"
  printf backup > "$target.dump"
  mkdir -p "$target/shared"
  : > "$target/shared/deploy.lock"
  flock -n "$target/shared/deploy.lock" sleep 30 &
  holder=$!
  sleep 1
  : > "$CALLS"
  if OPERATOR_CONTEXT=1 EXECUTE_HANDOFF=1 VALIDATE_SUDOERS=1 \
    bash "$script" --non-interactive --config "$fixture/locked-answers.json" \
      --skip-os-install --ref v-test --start-scheduler --apply > "$fixture/locked-log" 2>&1; then
    kill "$holder" 2>/dev/null || true
    fail 'AC1: a second deployment was accepted while the first held the lock'
  fi
  kill "$holder" 2>/dev/null || true
  wait "$holder" 2>/dev/null || true
  grep -q 'Another deployment is in progress' "$fixture/locked-log" || fail 'AC1: the rejection did not name the running deployment'
  ! grep -q 'refresh-units.sh' "$CALLS" || fail 'AC1: units were refreshed while another deployment held the lock'
}

case "${INSTALL_TEST_ONLY:-all}" in
  AC1) test_ac1_apply_refreshes_as_operator_and_restarts_units; echo 'OK (AC1 systemd apply smoke)'; exit ;;
  AC2) test_ac2_privilege_check_matches_rendered_sudoers; echo 'OK (AC2 privilege contract)'; exit ;;
  all) test_ac1_apply_refreshes_as_operator_and_restarts_units; test_ac1_refresh_is_rejected_while_another_deployment_holds_the_lock; test_ac2_privilege_check_matches_rendered_sudoers ;;
  *) fail 'INSTALL_TEST_ONLY must be AC1 or AC2' ;;
esac

rm -f "$CALLS"

for ref in candidate v-test "$sha"; do
  bash "$script" --non-interactive --config "$fixture/answers.json" --ref "$ref" > "$fixture/log" 2>&1
  grep -q 'DRY RUN' "$fixture/log" || fail 'missing dry run plan'
  grep -q 'DRY RUN: systemd unit' "$fixture/log" || fail 'dry run omitted the systemd unit diff plan'
  [[ ! -e "$fixture/node" && ! -e "$CALLS" ]] || fail 'dry run changed state or contacted a service'
done
! grep -q 'private-test-value' "$fixture/log" || fail 'secret in output'
chmod 644 "$fixture/answers.json"
if bash "$script" --config "$fixture/answers.json" --non-interactive > "$fixture/log" 2>&1; then fail 'public config accepted'; fi
chmod 600 "$fixture/answers.json"
if FAIL_STEP=validation bash "$script" --config "$fixture/answers.json" --non-interactive --skip-os-install --apply > "$fixture/log" 2>&1; then fail 'invalid service accepted'; fi
[[ ! -e "$fixture/node" ]] || fail 'failed validation changed node'
if FAIL_STEP=timezone bash "$script" --config "$fixture/answers.json" --non-interactive --skip-os-install --apply > "$fixture/log" 2>&1; then fail 'non-UTC database accepted'; fi
grep -q 'timezone MUST be UTC' "$fixture/log" || fail 'timezone diagnostic missing'
jq '.INSTALL_NODE="1"' "$fixture/answers.json" > "$fixture/validate.json"
chmod 600 "$fixture/validate.json"
FAIL_STEP=retry bash "$script" --config "$fixture/validate.json" --validate-only --apply <<< $'y\n\n\n\n\n\n\n\n' > "$fixture/log" 2>&1
grep -q 'retry' "$fixture/log" || fail 'validation did not re-prompt'
! grep -q 'install-node.sh' "$CALLS" || fail 'validate-only ran native installer'
[[ ! -e "$fixture/node" ]] || fail 'validate-only changed node'
mkdir -p "$fixture/node/releases/old" "$fixture/node/shared"
ln -s "$fixture/node/releases/old" "$fixture/node/current"
for failure in startup ui migrate import restart readiness horizon; do
  : > "$CALLS"
  if FAIL_STEP="$failure" bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --apply > "$fixture/log" 2>&1; then fail "ignored $failure"; fi
  [[ "$(readlink "$fixture/node/current")" == "$fixture/node/releases/old" ]] || fail 'rollback failed'
  if [[ "$failure" == startup ]]; then
    grep -q 'health-env=.*\.env-staged-' "$CALLS" || fail 'staged health check did not use the private candidate env'
    grep -q 'shared-env=absent' "$CALLS" || fail 'candidate env replaced shared env before its health check'
    if grep -Eq '^sudo .*systemctl stop' "$CALLS"; then fail 'wizard quiesced units before staged startup health passed'; fi
  fi
  ! grep -q 'private-test-value' "$fixture/log" || fail 'secret leaked on failure'
done
: > "$CALLS"
rm -- "$fixture/node/current"
bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --apply > "$fixture/log" 2>&1
[[ "$(readlink "$fixture/node/current")" != "$fixture/node/releases/old" ]] || fail 'release not activated'
grep -q 'artisan health:startup --role=web' "$CALLS" || fail 'primary startup health omitted web role'
! grep -q 'render-smoke' "$CALLS" || fail 'installer still runs the render smoke of the removed legacy UI'
grep -q 'artisan health:startup --role=worker' "$CALLS" || fail 'primary startup health omitted worker role'
startup_line="$(grep -n 'health:startup --role=web' "$CALLS" | head -1 | cut -d: -f1)"
stop_line="$(grep -n '/usr/bin/systemctl stop' "$CALLS" | head -1 | cut -d: -f1)"
[[ -n "$stop_line" ]] || fail 'deploy omitted systemd unit quiesce'
(( startup_line < stop_line )) || fail 'units were stopped before staged startup health passed'
! grep -q 'refresh-units.sh' "$CALLS" || fail 'service account attempted to refresh systemd units'
[[ "$(stat -c '%a' "$fixture/node/shared/.env")" == 640 ]] || fail 'unsafe env mode'
grep -q "^SENTRY_RELEASE=\"$sha\"$" "$fixture/node/shared/.env" || fail 'deployed commit missing from SENTRY_RELEASE'
! grep -q '^JAVMETA_UI_LOGIN_REQUIRED=' "$fixture/node/shared/.env" || fail 'database-backed UI login setting leaked into env'
[[ "$(stat -c '%a' "$fixture/node.credentials")" == 600 ]] || fail 'unsafe credentials mode'
grep -q 'OWNER_PASSWORD=private-owner-password' "$fixture/node.credentials" || fail 'owner password not captured'
owner_runs="$(grep -c 'operations:make-super-admin' "$CALLS" || true)"
grep -q 'artisan es:setup' "$CALLS" || fail 'missing ES setup'
grep -q 'artisan crawler:sync-sources' "$CALLS" || fail 'missing source sync'
grep -q 'artisan observability:import' "$CALLS" || fail 'missing observability provisioning'
grep -q 'artisan settings:purge-telegram-credentials' "$CALLS" || fail 'legacy Telegram credentials were not purged'
migrate_line="$(grep -n 'artisan migrate --force' "$CALLS" | head -1 | cut -d: -f1)"
import_line="$(grep -n 'artisan settings:import-env' "$CALLS" | head -1 | cut -d: -f1)"
purge_line="$(grep -n 'artisan settings:purge-telegram-credentials' "$CALLS" | head -1 | cut -d: -f1)"
obs_line="$(grep -n 'artisan observability:import' "$CALLS" | head -1 | cut -d: -f1)"
(( migrate_line < import_line && import_line < purge_line && purge_line < obs_line )) || fail 'observability provisioning must run after settings import and purge'
grep -q "CRAWLERX_PLAYWRIGHT_SCRIPT=\"$fixture/node/current/vendor/" "$fixture/node/shared/.env" || fail 'Playwright path not under root'
# Re-runs preserve the generated key and existing configuration.
cp "$fixture/node/shared/.env" "$fixture/env-before"
cp "$fixture/node.credentials" "$fixture/credentials-before"
bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --apply > "$fixture/log" 2>&1
cmp "$fixture/env-before" "$fixture/node/shared/.env" || fail 'rerun changed env'
cmp "$fixture/credentials-before" "$fixture/node.credentials" || fail 'rerun changed credentials'
[[ "$(grep -c 'operations:make-super-admin' "$CALLS" || true)" == "$owner_runs" ]] || fail 'rerun rotated the owner password'
for ref in candidate v-test "$sha"; do
  bash "$script" --non-interactive --config "$fixture/answers.json" --ref "$ref" --skip-os-install --no-start --apply > "$fixture/log" 2>&1
  [[ "$(git -C "$fixture/node/current" rev-parse HEAD)" == "$sha" ]] || fail 'wrong selected commit'
done
grep -q '^JAVMETA_SENTRY_DSN=' "$fixture/node/shared/.env" || fail 'mandatory Sentry was dropped from the env'
grep -q '^MONGO_AUTH_SOURCE="fixture"$' "$fixture/node/shared/.env" || fail 'Mongo auth source did not follow selected database'
if bash "$script" --non-interactive --config "$fixture/answers.json" --ci-check > "$fixture/log" 2>&1; then fail 'empty explicit CI gate accepted'; fi
grep -q 'requires CI_CHECKS' "$fixture/log" || fail 'missing CI gate diagnostic'
if bash "$script" --non-interactive --config "$fixture/answers.json" --no-systemd --apply > "$fixture/log" 2>&1; then fail 'simulated units counted as readiness'; fi
grep -q 'requires --no-start' "$fixture/log" || fail 'missing unit simulation diagnostic'
if FAIL_STEP=scheduler bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --start-scheduler --apply > "$fixture/log" 2>&1; then fail 'unhealthy scheduler accepted'; fi
grep -q 'artisan health:startup --role=scheduler' "$CALLS" || fail 'scheduler startup health was omitted when the scheduler was enabled'
# The wizard stops before promoting the candidate env when the scheduler-only policy fails.
env_before_scheduler_health="$(sha256sum "$fixture/node/shared/.env")"
if FAIL_STEP=startup-scheduler bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --start-scheduler --apply > "$fixture/log" 2>&1; then fail 'failed scheduler health accepted'; fi
grep -q 'shared-env=present' "$CALLS" || fail 'scheduler health did not preserve the active shared env'
[[ "$(sha256sum "$fixture/node/shared/.env")" == "$env_before_scheduler_health" ]] || fail 'failed scheduler health changed the active shared env'
# Default credentials stay with the service-owned release target after sudo handoff.
jq --arg target "$fixture/default-node" 'del(.CREDENTIALS_FILE) | .TARGET_DIR=$target' "$fixture/answers.json" > "$fixture/default-answers.json"
chmod 600 "$fixture/default-answers.json"
bash "$script" --non-interactive --config "$fixture/default-answers.json" --skip-os-install --no-start --apply > "$fixture/log" 2>&1
[[ "$(stat -c '%a' "$fixture/default-node/shared/XCrawler-credentials.txt")" == 600 ]] || fail 'unsafe default credentials mode'
grep -q 'OWNER_PASSWORD=private-owner-password' "$fixture/default-node/shared/XCrawler-credentials.txt" || fail 'default credentials file was not written'
# Example entries are all declared; optional/empty values must be explicit too.
sed -n 's/^\([A-Z][A-Z0-9_]*\)=.*/\1/p' "$root/deploy/production/env.production.example" | sort -u > "$fixture/example"
jq -r '.services[].fields[].key' "$root/deploy/manifest.json" | sort -u > "$fixture/manifest"
[[ -z "$(comm -23 "$fixture/example" "$fixture/manifest")" ]] || fail 'manifest misses example keys'
if grep -REn --include='*.sh' '^[[:space:]]*[^#[:space:]].*(develop|master|origin/)' "$root/deploy"; then fail 'branch literal in executable logic'; fi
# A worker must not migrate a database shared with the primary.
: > "$CALLS"
bash "$script" --non-interactive --config "$fixture/answers.json" --role worker --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1
! grep -Eq 'artisan (migrate|es:setup|settings:import-env|crawler:sync-sources|observability:import|operations:make-super-admin)' "$CALLS" || fail 'worker ran migrations'
grep -q 'artisan settings:assert-worker-bootstrap' "$CALLS" || fail 'worker did not verify primary worker settings'
grep -q 'no migrations' "$fixture/log" || fail 'worker migration skip not disclosed'
! grep -q 'private-test-value\|private-owner-password' "$fixture/log" || fail 'worker leaked credentials'
current_before_worker_check="$(readlink "$fixture/node/current")"
: > "$CALLS"
if FAIL_STEP=worker-bootstrap bash "$script" --non-interactive --config "$fixture/answers.json" --role worker --skip-os-install --apply > "$fixture/log" 2>&1; then fail 'worker restarted without imported primary settings'; fi
grep -q 'artisan settings:assert-worker-bootstrap' "$CALLS" || fail 'worker bootstrap gate was not called'
if grep -q 'systemctl stop' "$CALLS"; then fail 'worker units stopped before bootstrap was verified'; fi
[[ "$(readlink "$fixture/node/current")" == "$current_before_worker_check" ]] || fail 'worker bootstrap gate switched current release'
if bash "$script" --non-interactive --config "$fixture/answers.json" --role worker --target "$fixture/fresh-worker" > "$fixture/log" 2>&1; then fail 'new worker accepted without primary APP_KEY'; fi
grep -q 'copy the primary shared env/key' "$fixture/log" || fail 'missing worker key diagnostic'
# A hand-built node: adopt its env without losing the APP_KEY padding or the settings of the services it already runs.
adopt="$fixture/adopt"
mkdir -p "$adopt/shared"
cat > "$adopt/shared/.env" <<ENV
APP_KEY=base64:aGFuZC1idWlsdC1rZXktMzItYnl0ZXMtcGFkZGluZw=
JAVMETA_SENTRY_DSN=https://public@sentry.invalid/1
JAVMETA_OWNER_ADMIN_TOKEN=hand-built-token
OLLAMA_URL=http://ollama.invalid:11434
TELEGRAM_BOT_TOKEN="123:hand-built"
TELEGRAM_CHAT_ID=-100123
EXTRA_UNMANAGED=kept=
ENV
chmod 600 "$adopt/shared/.env"
: > "$CALLS"
# The answers file of such a node knows nothing about the optional services it already runs.
jq 'del(.JAVMETA_SENTRY_DSN, .SENTRY_ENVIRONMENT, .JAVMETA_OWNER_ADMIN_TOKEN, .JAVMETA_MCP_API_KEY, .OLLAMA_URL, .TELEGRAM_API_BASE, .TELEGRAM_BOT_TOKEN, .TELEGRAM_CHAT_ID, .EMBEDDER_URL)' "$fixture/answers.json" > "$fixture/adopt.json"
chmod 600 "$fixture/adopt.json"
bash "$script" --non-interactive --config "$fixture/adopt.json" --target "$adopt" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1 || { cat "$fixture/log" >&2; fail 'hand-built node was not adopted'; }
grep -q '^APP_KEY="base64:aGFuZC1idWlsdC1rZXktMzItYnl0ZXMtcGFkZGluZw="$' "$adopt/shared/.env" || fail 'APP_KEY padding lost on adoption'
grep -q '^JAVMETA_SENTRY_DSN="https://public@sentry.invalid/1"$' "$adopt/shared/.env" || fail 'Sentry setting dropped on adoption'
for setting in ui_security.owner_admin_token ai.ollama_url; do
  grep -q "$setting" "$CALLS" || grep -q 'settings:import-env' "$CALLS" || fail "database-bound $setting not imported on adoption"
done
grep -q '^TELEGRAM_BOT_TOKEN="123:hand-built"$' "$adopt/shared/.env" || fail 'Telegram setting dropped on adoption'
grep -q '^EXTRA_UNMANAGED=kept=$' "$adopt/shared/.env" || fail 'unmanaged key changed on adoption'
! grep -q 'hand-built-token\|123:hand-built' "$fixture/log" || fail 'adopted secret leaked into the log'
# Sentry is mandatory: an operator cannot disable it, even on a node that already has its settings.
rm -rf "$adopt"; mkdir -p "$adopt/shared"
printf 'JAVMETA_SENTRY_DSN=https://public@sentry.invalid/1\n' > "$adopt/shared/.env"; chmod 600 "$adopt/shared/.env"
jq '.SERVICE_SENTRY_ENABLED="0"' "$fixture/adopt.json" > "$fixture/disable.json"; chmod 600 "$fixture/disable.json"
if bash "$script" --non-interactive --config "$fixture/disable.json" --target "$adopt" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1; then fail 'mandatory Sentry was disabled by the operator'; fi
grep -q 'mandatory' "$fixture/log" || fail 'missing diagnostic for a disabled mandatory service'
grep -q '^JAVMETA_SENTRY_DSN=' "$adopt/shared/.env" || fail 'refused disable changed the env'
# A node that only has the documented alias SENTRY_LARAVEL_DSN is adopted: the alias becomes the canonical DSN.
alias="$fixture/alias"
rm -rf "$alias"; mkdir -p "$alias/shared"
printf 'SENTRY_LARAVEL_DSN=https://alias@sentry.invalid/2\n' > "$alias/shared/.env"; chmod 600 "$alias/shared/.env"
bash "$script" --non-interactive --config "$fixture/adopt.json" --target "$alias" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1 || { cat "$fixture/log" >&2; fail 'a node with only SENTRY_LARAVEL_DSN was refused'; }
grep -q '^JAVMETA_SENTRY_DSN=.*alias@sentry.invalid/2' "$alias/shared/.env" || fail 'the SENTRY_LARAVEL_DSN alias was not adopted as JAVMETA_SENTRY_DSN'
# The canonical key wins over the alias.
rm -rf "$alias"; mkdir -p "$alias/shared"
printf 'SENTRY_LARAVEL_DSN=https://alias@sentry.invalid/2\nJAVMETA_SENTRY_DSN=https://canonical@sentry.invalid/3\n' > "$alias/shared/.env"; chmod 600 "$alias/shared/.env"
bash "$script" --non-interactive --config "$fixture/adopt.json" --target "$alias" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1 || { cat "$fixture/log" >&2; fail 'a node with both DSN keys was refused'; }
grep -q '^JAVMETA_SENTRY_DSN=.*canonical@sentry.invalid/3' "$alias/shared/.env" || fail 'the alias overrode the canonical JAVMETA_SENTRY_DSN'
# A production install without any Sentry DSN stops before it changes anything and names the key.
nosentry="$fixture/nosentry"
jq '.JAVMETA_SENTRY_DSN=""' "$fixture/answers.json" > "$fixture/nodsn.json"; chmod 600 "$fixture/nodsn.json"
if bash "$script" --non-interactive --config "$fixture/nodsn.json" --target "$nosentry" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1; then fail 'install without a Sentry DSN accepted'; fi
grep -q 'JAVMETA_SENTRY_DSN' "$fixture/log" || fail 'missing diagnostic naming JAVMETA_SENTRY_DSN'
[[ ! -e "$nosentry/current" && ! -e "$nosentry/releases" ]] || fail 'install without a Sentry DSN changed the node'
# The operator is not the service account and the OS packages are not installed here: the sudoers still gets written.
: > "$CALLS"
jq '.SERVICE_USER="svc-other"' "$fixture/answers.json" > "$fixture/other.json"; chmod 600 "$fixture/other.json"
bash "$script" --non-interactive --config "$fixture/other.json" --target "$fixture/other-node" --skip-os-install --apply > "$fixture/log" 2>&1 || { cat "$fixture/log" >&2; fail 'operator-run apply failed'; }
grep -q 'install-sudoers.sh' "$CALLS" || fail 'sudoers not installed for a node whose OS install was skipped'
sudoers_line="$(grep -n 'install-sudoers.sh' "$CALLS" | head -1 | cut -d: -f1)"
handoff_line="$(grep -n 'sudo.* -u svc-other' "$CALLS" | head -1 | cut -d: -f1)"
if [[ -z "$handoff_line" ]] || (( sudoers_line >= handoff_line )); then fail 'sudoers must be installed before the hand-off to the service account'; fi
: > "$CALLS"
bash "$script" --non-interactive --config "$fixture/other.json" --target "$fixture/other-node" --skip-os-install --no-systemd --no-start --apply > "$fixture/log" 2>&1 || fail 'no-systemd apply failed'
! grep -q 'install-sudoers.sh' "$CALLS" || fail 'sudoers touched although systemd is not managed'
# A service account without its sudo grants is refused before any change, with the commands it may not run.
: > "$CALLS"
current_before_privileges="$(readlink "$fixture/node/current")"
if FAIL_STEP=privileges bash "$script" --non-interactive --config "$fixture/answers.json" --skip-os-install --apply > "$fixture/log" 2>&1; then fail 'apply accepted a service account without sudo grants'; fi
grep -q 'may not run' "$fixture/log" || fail 'missing privilege diagnostic'
! grep -q 'systemctl stop' "$CALLS" || fail 'units were stopped although the grants are missing'
[[ "$(readlink "$fixture/node/current")" == "$current_before_privileges" ]] || fail 'release changed although the grants are missing'
# --validate-only is the read-only parity of the node: a table, or --json, and the exit code of the comparison.
set +e
report="$(bash "$script" --validate-only --target "$fixture/no-such-node" --service-user fixture-user --role worker 2>&1)"; parity_code=$?
set -e
if [[ "$parity_code" != 1 ]] || ! grep -q '^CHECK ' <<< "$report" || ! grep -q 'Parity on' <<< "$report"; then fail '--validate-only did not print the parity table'; fi
set +e
report="$(bash "$script" --validate-only --json --target "$fixture/no-such-node" --service-user fixture-user --role worker 2>&1)"; parity_code=$?
set -e
if [[ "$parity_code" != 1 ]] || ! jq -e '.rows | length > 10' <<< "$report" >/dev/null; then fail '--validate-only --json is not valid json'; fi
if bash "$script" --validate-only --role worker > "$fixture/log" 2>&1; then fail '--validate-only accepted a missing target'; fi
[[ "$(bash "$script" --validate-only --role worker >/dev/null 2>&1; echo $?)" == 2 ]] || fail 'missing parity arguments must exit 2'
grep -q 'needs --target and --service-user' "$fixture/log" || fail 'missing parity diagnostic'
# The target may come from the environment while the private config names only the service user.
printf '{"SERVICE_USER":"fixture-user"}' > "$fixture/partial.json"; chmod 600 "$fixture/partial.json"
set +e; report="$(TARGET_DIR="$fixture/no-such-node" bash "$script" --validate-only --config "$fixture/partial.json" --role worker 2>&1)"; parity_code=$?; set -e
if [[ "$parity_code" != 1 ]] || ! grep -q 'dir.target' <<< "$report"; then fail 'the environment target was replaced by an absent config key'; fi
# Observability provisioning in deploy/production.sh must be non-fatal: a failing import warns and continues the deployment.
: > "$CALLS"
current_before_obs_fail="$(readlink "$fixture/node/current")"
FAIL_STEP=observability-import bash "$root/deploy/production.sh" --non-interactive --config "$fixture/answers.json" --skip-os-install --apply > "$fixture/log" 2>&1 || { cat "$fixture/log" >&2; fail 'deploy/production.sh failed when observability:import failed'; }
grep -q 'artisan observability:import' "$CALLS" || fail 'deploy/production.sh did not invoke observability:import'
grep -q '^START: Provision OpenObserve dashboards and alerts$' "$fixture/log" || fail 'deploy/production.sh omitted START line for observability provisioning'
grep -q '^WARNING: Provision OpenObserve dashboards and alerts ([0-9]*s), exit status 1; continuing deployment$' "$fixture/log" || fail 'deploy/production.sh did not warn and continue after observability:import failure'
! grep -q '^FAILED: release' "$fixture/log" || fail 'observability:import failure triggered rollback'
grep -q 'artisan optimize:clear --except=cache' "$CALLS" || fail 'deploy did not continue to optimize:clear after observability:import failure'
grep -q '/usr/bin/systemctl restart' "$CALLS" || fail 'deploy did not continue to service restarts after observability:import failure'
[[ "$(readlink "$fixture/node/current")" != "$current_before_obs_fail" ]] || fail 'deploy did not activate the new release after observability:import failure'
grep -q "^Deployed $sha;" "$fixture/log" || fail 'deploy did not finish after observability:import failure'
! grep -q 'private-test-value' "$fixture/log" || fail 'secret leaked when observability:import failed'
echo 'OK (44 install wizard scenarios; AC1, AC2, and non-fatal observability provisioning passed)'

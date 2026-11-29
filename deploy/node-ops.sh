#!/usr/bin/env bash
# Host side of fleet.sh: the gates of a release, the throughput baseline, the release status and the rollback of one node.
# Every command prints one JSON object. Exit codes: 0 done, 1 a gate failed or the step failed, 2 usage, 3 not decidable.
#   node-ops.sh status   --target DIR --service-user U
#   node-ops.sh baseline --target DIR --service-user U --minutes M
#   node-ops.sh mark     --target DIR --service-user U           records the release that is current now as the one a rollback returns to
#   node-ops.sh gates    --target DIR --service-user U --role primary|worker --baseline N --tolerance PERCENT --minutes M [--php-binary P]
#   node-ops.sh rollback --target DIR --service-user U --role primary|worker [--unit-prefix P] [--fpm-unit U --nginx-unit U --exporter-unit U]
set -Eeuo pipefail
set +x
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
manifest="$root/deploy/manifest.json"

die_usage() { printf 'node-ops: %s\n' "$1" >&2; exit 2; }
default_of() { jq -r --arg key "$1" '[.options[] | select(.key == $key) | .default][0] // ""' "$manifest"; }

command="${1:-}"; [[ -n "$command" ]] || die_usage 'a command is required (status, baseline, mark, gates, rollback)'
shift
TARGET_DIR='' SERVICE_USER='' NODE_ROLE=primary UNIT_PREFIX="$(default_of UNIT_PREFIX)" baseline='' tolerance=50 minutes=5 PHP_BINARY=php
FPM_UNIT="${FPM_UNIT:-$(default_of FPM_UNIT)}" NGINX_UNIT="${NGINX_UNIT:-$(default_of NGINX_UNIT)}" EXPORTER_UNIT="${EXPORTER_UNIT:-$(default_of EXPORTER_UNIT)}"
while (( $# )); do
  (( $# >= 2 )) || die_usage "$1 needs a value"
  case "$1" in
    --target) TARGET_DIR="$2" ;; --service-user) SERVICE_USER="$2" ;; --role) NODE_ROLE="$2" ;; --unit-prefix) UNIT_PREFIX="$2" ;;
    --baseline) baseline="$2" ;; --tolerance) tolerance="$2" ;; --minutes) minutes="$2" ;; --php-binary) PHP_BINARY="$2" ;;
    --fpm-unit) FPM_UNIT="$2" ;; --nginx-unit) NGINX_UNIT="$2" ;; --exporter-unit) EXPORTER_UNIT="$2" ;;
    *) die_usage "unknown option: $1" ;;
  esac
  shift 2
done
[[ "$TARGET_DIR" =~ ^/[a-zA-Z0-9_./-]+$ && "$TARGET_DIR" != / ]] || die_usage '--target must be an absolute directory'
[[ "$SERVICE_USER" =~ ^[a-z_][a-z0-9_-]*$ && "$SERVICE_USER" != root ]] || die_usage '--service-user must be a non-root account name'
[[ "$NODE_ROLE" =~ ^(primary|worker)$ ]] || die_usage '--role must be primary or worker'
[[ "$UNIT_PREFIX" =~ ^[a-zA-Z0-9_-]+$ ]] || die_usage 'invalid --unit-prefix'
# Plain decimal numbers only: a leading zero would be read as octal by the arithmetic below.
[[ "$minutes" =~ ^[1-9][0-9]*$ && "$tolerance" =~ ^(0|[1-9][0-9]?|100)$ ]] || die_usage '--minutes and --tolerance must be decimal numbers (the tolerance 0 to 100)'
[[ -z "$baseline" || "$baseline" =~ ^(0|[1-9][0-9]*)$ ]] || die_usage '--baseline must be a decimal number'
[[ "$PHP_BINARY" =~ ^[a-zA-Z0-9_./+-]+$ && "$FPM_UNIT $NGINX_UNIT $EXPORTER_UNIT" =~ ^[a-zA-Z0-9_@.-]+\ [a-zA-Z0-9_@.-]+\ [a-zA-Z0-9_@.-]+$ ]] || die_usage 'invalid --php-binary or unit name'

# Commands of the application run as the service account, with a fallback to sudo for the operator.
run_as() {
  if [[ "$(id -un)" == "$SERVICE_USER" ]]; then "$@"; else sudo -n -u "$SERVICE_USER" "$@"; fi
}
# Existence checked: an absent link is no release at all.
current_release() { readlink -e "$TARGET_DIR/current" 2>/dev/null || true; }
mark_file() { printf '%s' "$TARGET_DIR/shared/previous-release"; }
# The release a rollback returns to: the one the node ran before the deploy (written by `mark`), never guessed from the
# newest directory, because a failed release stays on disk. It must still exist under releases/ and differ from the current one.
previous_release() {
  local recorded current candidate
  recorded="$(run_as cat -- "$(mark_file)" 2>/dev/null)" || return 1
  current="$(current_release)"
  candidate="$(readlink -e "$recorded" 2>/dev/null)" || return 1
  [[ "$candidate" == "$(readlink -e "$TARGET_DIR/releases")"/* && "$candidate" != "$current" && -d "$candidate" ]] || return 1
  printf '%s' "$candidate"
}
read_env() { run_as cat -- "$TARGET_DIR/shared/.env" 2>/dev/null; }
env_value() { # KEY from the env content in $env_content, decoded like the wizard writes it
  local line key="$1" value
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "${line%%=*}" == "$key" ]] || continue
    value="${line#*=}"
    if [[ "$value" == \"*\" ]]; then value="${value:1:${#value}-2}"; value="${value//\\\$/\$}"; value="${value//\\\"/\"}"; value="${value//\\\\/\\}"
    elif [[ "$value" == \'*\' ]]; then value="${value:1:${#value}-2}"; fi
    printf '%s' "$value"; return 0
  done <<< "$env_content"
  return 1
}

# Successful fetch attempts of this node in the last minutes: the figure the throughput gate compares.
throughput() {
  local env_content count node
  env_content="$(read_env)" || return 3
  node="$(env_value JAVMETA_NODE_NAME || true)"
  [[ "$node" =~ ^[a-zA-Z0-9_.-]+$ ]] || return 3
  count="$(PGPASSWORD="$(env_value DB_PASSWORD || true)" PGSSLMODE="$(env_value DB_SSLMODE || echo prefer)" psql -Atq -h "$(env_value DB_HOST || true)" -p "$(env_value DB_PORT || echo 5432)" -U "$(env_value DB_USERNAME || true)" -d "$(env_value DB_DATABASE || true)" \
    -c "SELECT count(*) FROM crawl_fetch_attempts WHERE outcome = 'ok' AND node = '$node' AND created_at > now() - interval '$minutes minutes'" 2>/dev/null)" || return 3
  [[ "$count" =~ ^[0-9]+$ ]] || return 3
  printf '%s' "$count"
}

cmd_status() {
  local current previous sha=''
  current="$(current_release)"
  previous="$(previous_release || true)"
  [[ -z "$current" ]] || sha="$(git -C "$current" rev-parse HEAD 2>/dev/null || true)"
  jq -n --arg current "${current##*/}" --arg previous "${previous##*/}" --arg sha "$sha" --arg role "$NODE_ROLE" \
    '{role: $role, current: (if $current == "" then null else $current end), previous: (if $previous == "" then null else $previous end), sha: (if $sha == "" then null else $sha end)}'
}

cmd_baseline() {
  local count
  if count="$(throughput)"; then jq -n --argjson count "$count" --argjson minutes "$minutes" '{baseline: $count, minutes: $minutes}'
  else jq -n '{baseline: null, error: "the throughput could not be read"}'; exit 3; fi
}

cmd_gates() {
  [[ -n "$baseline" ]] || die_usage 'gates needs --baseline'
  local current="$TARGET_DIR/current" results=() failed=0 unknown=0 name code now minimum
  gate() { # NAME COMMAND...
    name="$1"; shift
    if (cd "$current" && "$@") >/dev/null 2>&1; then results+=("$name"$'\tok'); else results+=("$name"$'\tfailed'); failed=1; fi
  }
  gate staging:readiness run_as "$PHP_BINARY" artisan staging:readiness
  if [[ "$NODE_ROLE" == primary ]]; then gate health:startup:web run_as "$PHP_BINARY" artisan health:startup --role=web; fi
  gate health:startup:worker run_as "$PHP_BINARY" artisan health:startup --role=worker
  gate horizon run_as "$PHP_BINARY" "$current/deploy/lib/readiness.php" 0
  if now="$(throughput)"; then
    # Rounded up: a baseline of 1 with a tolerance of 50 still needs 1, not 0.
    minimum=$(( (baseline * (100 - tolerance) + 99) / 100 ))
    if (( now >= minimum )); then results+=("throughput"$'\tok'); else results+=("throughput"$'\tfailed'); failed=1; fi
  else results+=("throughput"$'\tunknown'); unknown=1; now=null; fi
  printf '%s\n' "${results[@]}" | jq -R -s --argjson baseline "$baseline" --argjson now "${now:-null}" --argjson tolerance "$tolerance" --argjson minutes "$minutes" \
    '{gates: (split("\n") | map(select(length > 0) | split("\t") | {gate: .[0], state: .[1]})), throughput: {baseline: $baseline, now: $now, tolerance_percent: $tolerance, minutes: $minutes}}'
  if (( failed )); then exit 1; elif (( unknown )); then exit 3; fi
}

cmd_mark() {
  local current
  current="$(current_release)"
  [[ -n "$current" ]] || { jq -n '{marked: false, error: "there is no current release"}'; exit 1; }
  printf '%s\n' "$current" | run_as tee -- "$(mark_file)" >/dev/null || { jq -n '{marked: false, error: "the release could not be recorded"}'; exit 1; }
  jq -n --arg release "${current##*/}" '{marked: true, release: $release}'
}

cmd_rollback() {
  local current previous units unit lock="$TARGET_DIR/shared/deploy.lock"
  current="$(current_release)"
  previous="$(previous_release)" || { jq -n '{rolled_back: false, error: "there is no recorded earlier release"}'; exit 1; }
  # The same lock the installer holds for a whole release: a rollback never interleaves with a running install.
  # shellcheck disable=SC2016 # the inner shell expands its own arguments
  if ! run_as flock -n "$lock" bash -c 'ln -s "$1" "$2" && mv -Tf "$2" "$3"' _ "$previous" "$TARGET_DIR/.rollback-$$" "$TARGET_DIR/current"; then
    run_as rm -f -- "$TARGET_DIR/.rollback-$$" || true
    jq -n '{rolled_back: false, error: "a deploy holds the lock or the release could not be switched"}'; exit 1
  fi
  run_as rm -f -- "$(mark_file)" || true
  units="$UNIT_PREFIX-embedder $UNIT_PREFIX-horizon $EXPORTER_UNIT"
  if [[ "$NODE_ROLE" == primary ]]; then
    units="$FPM_UNIT $NGINX_UNIT $units"
    # A scheduler that runs keeps the release it started in; one that was stopped on purpose stays stopped.
    ! systemctl is-active --quiet "$UNIT_PREFIX-scheduler" 2>/dev/null || units="$units $UNIT_PREFIX-scheduler"
  fi
  for unit in $units; do sudo -n /usr/bin/systemctl restart "$unit" || { jq -n --arg unit "$unit" '{rolled_back: false, error: ("the release was switched back but the unit " + $unit + " did not restart")}'; exit 1; }; done
  jq -n --arg from "${current##*/}" --arg to "${previous##*/}" '{rolled_back: true, from: $from, to: $to}'
}

case "$command" in
  status) cmd_status ;;
  baseline) cmd_baseline ;;
  mark) cmd_mark ;;
  gates) cmd_gates ;;
  rollback) cmd_rollback ;;
  *) die_usage "unknown command: $command" ;;
esac

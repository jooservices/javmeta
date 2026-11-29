#!/usr/bin/env bash
# Read-only parity validation of one node against what the install wizard would build. Changes nothing, prints no secret.
# Exit codes: 0 every check matches, 1 at least one difference, 2 usage error, 3 a check could not be decided.
set -Eeuo pipefail
set +x
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
manifest="$root/deploy/manifest.json"
# shellcheck source=deploy/lib/node-template.sh
source "$root/deploy/lib/node-template.sh"

usage() {
  printf 'Usage: %s --target DIR --service-user USER [--service-group G] --role primary|worker [--unit-prefix P] [--ui-host H] [--cc-host H] [--gatekeeper IP] [--php-binary P] [--embedder-bind A] [--embedder-port N] [--probe] [--json]\n' "${0##*/}" >&2
}
die_usage() { printf 'parity: %s\n' "$1" >&2; usage; exit 2; }
default_of() { jq -r --arg key "$1" '[.options[] | select(.key == $key) | .default][0] // ""' "$manifest"; }

TARGET_DIR='' SERVICE_USER='' SERVICE_GROUP='' NODE_ROLE=primary json=0 probe=0
UNIT_PREFIX="$(default_of UNIT_PREFIX)" UI_HOST='' CC_HOST='' GATEKEEPER_ADDRESS="$(default_of GATEKEEPER_ADDRESS)"
# The values the units are rendered from: a flag or an inherited variable first, the manifest default only when none was given.
PHP_BINARY="${PHP_BINARY:-$(default_of PHP_BINARY)}" EMBEDDER_BIND="${EMBEDDER_BIND:-$(default_of EMBEDDER_BIND)}" EMBEDDER_PORT="${EMBEDDER_PORT:-$(default_of EMBEDDER_PORT)}"
FPM_UNIT="${FPM_UNIT:-$(default_of FPM_UNIT)}" NGINX_UNIT="${NGINX_UNIT:-$(default_of NGINX_UNIT)}" EXPORTER_UNIT="${EXPORTER_UNIT:-$(default_of EXPORTER_UNIT)}"
while (( $# )); do
  case "$1" in
    --target|--service-user|--service-group|--role|--unit-prefix|--ui-host|--cc-host|--gatekeeper|--php-binary|--embedder-bind|--embedder-port)
      (( $# >= 2 )) || die_usage "$1 needs a value" ;;
  esac
  case "$1" in
    --target) TARGET_DIR="$2"; shift 2 ;;
    --service-user) SERVICE_USER="$2"; shift 2 ;;
    --service-group) SERVICE_GROUP="$2"; shift 2 ;;
    --role) NODE_ROLE="$2"; shift 2 ;;
    --unit-prefix) UNIT_PREFIX="$2"; shift 2 ;;
    --ui-host) UI_HOST="$2"; shift 2 ;;
    --cc-host) CC_HOST="$2"; shift 2 ;;
    --gatekeeper) GATEKEEPER_ADDRESS="$2"; shift 2 ;;
    --php-binary) PHP_BINARY="$2"; shift 2 ;;
    --embedder-bind) EMBEDDER_BIND="$2"; shift 2 ;;
    --embedder-port) EMBEDDER_PORT="$2"; shift 2 ;;
    --probe) probe=1; shift ;;
    --json) json=1; shift ;;
    --help|-h) usage; exit 0 ;;
    *) die_usage "unknown option: $1" ;;
  esac
done
[[ "$TARGET_DIR" =~ ^/[a-zA-Z0-9_./-]+$ && "$TARGET_DIR" != / ]] || die_usage '--target must be an absolute directory'
[[ "$SERVICE_USER" =~ ^[a-z_][a-z0-9_-]*$ && "$SERVICE_USER" != root ]] || die_usage '--service-user must be a non-root account name'
[[ "$NODE_ROLE" =~ ^(primary|worker)$ ]] || die_usage '--role must be primary or worker'
SERVICE_GROUP="${SERVICE_GROUP:-$SERVICE_USER}"
[[ "$UNIT_PREFIX" =~ ^[a-zA-Z0-9_-]+$ ]] || die_usage 'invalid --unit-prefix'
export TARGET_DIR SERVICE_USER NODE_ROLE UNIT_PREFIX UI_HOST CC_HOST GATEKEEPER_ADDRESS PHP_BINARY EMBEDDER_BIND EMBEDDER_PORT FPM_UNIT NGINX_UNIT EXPORTER_UNIT

# The node paths come from the manifest; a PARITY_<NAME> variable replaces one (tests, non-standard hosts).
node_path() {
  local override="PARITY_${1^^}"
  if [[ -n "${!override:-}" ]]; then printf '%s' "${!override}"; else jq -er --arg key "$1" '.node[$key]' "$manifest"; fi
}
unit_dir="$(node_path unit_dir)" sudoers_dir="$(node_path sudoers_dir)" fpm_dir="$(node_path fpm_pool_dir)"
nginx_dir="$(node_path nginx_available)" nginx_enabled="$(node_path nginx_enabled)" ca_dir="$(node_path ca_directory)"
rows=()
statuses=()
# add_row CHECK EXPECTED ACTUAL [STATUS]; the status is OK when expected equals actual unless one is given.
add_row() {
  local status="${4:-}"
  if [[ -z "$status" ]]; then if [[ "$2" == "$3" ]]; then status=OK; else status=DIFF; fi; fi
  rows+=("$1"$'\t'"$2"$'\t'"$3"$'\t'"$status")
  statuses+=("$status")
}
# Reads a file the service account owns; falls back to sudo when the operator cannot read it directly.
read_node_file() {
  cat -- "$1" 2>/dev/null || sudo -n cat -- "$1" 2>/dev/null
}

check_users() {
  if id -u "$SERVICE_USER" >/dev/null 2>&1; then add_row 'user.service' "$SERVICE_USER exists" "$SERVICE_USER exists"; else add_row 'user.service' "$SERVICE_USER exists" 'missing'; fi
  if id -nG www-data 2>/dev/null | tr ' ' '\n' | grep -Fxq "$SERVICE_USER"; then add_row 'user.www-data-group' "www-data in $SERVICE_USER" "www-data in $SERVICE_USER"
  else add_row 'user.www-data-group' "www-data in $SERVICE_USER" 'not a member'; fi
}

check_directories() {
  local entry path mode expected actual
  for entry in 'target:2750' 'releases:2750' 'shared:2750' 'shared/storage/app/private:2770' 'shared/storage/app/public:2770' 'shared/storage/framework/cache/data:2770' 'shared/storage/framework/sessions:2770' 'shared/storage/framework/views:2770' 'shared/storage/logs:2770'; do
    path="$TARGET_DIR/${entry%%:*}" mode="${entry##*:}"
    [[ "${entry%%:*}" != target ]] || path="$TARGET_DIR"
    expected="$SERVICE_USER:$SERVICE_GROUP $mode"
    if [[ -d "$path" ]]; then actual="$(stat -c '%U:%G %a' "$path")"; else actual='missing'; fi
    add_row "dir.${entry%%:*}" "$expected" "$actual"
  done
}

check_units() {
  local output line unit
  if ! output="$(sync_node_units "$root/deploy/production/node" "$unit_dir" "$NODE_ROLE" "$UNIT_PREFIX" dry-run 0 2>&1)"; then
    add_row 'units' 'rendered templates' "cannot compare: ${output##*$'\n'}" UNKNOWN; return
  fi
  local changed=0
  while IFS= read -r line; do
    case "$line" in
      UPDATE:*|REMOVE:*) unit="${line#*: }"; add_row "unit.${unit##*/}" 'matches the template' "${line%%:*}" DIFF; changed=1 ;;
      UNCHANGED:*) unit="${line#*: }"; add_row "unit.${unit##*/}" 'matches the template' 'matches the template' ;;
    esac
  done <<< "$output"
  (( changed )) || true
}

check_sudoers() {
  local expected actual
  expected="$(bash "$root/deploy/production/node/install-sudoers.sh" --print | sha256sum | cut -c1-16)"
  if actual="$(read_node_file "$sudoers_dir/$UNIT_PREFIX-units")"; then
    add_row 'sudoers' "sha256 $expected" "sha256 $(printf '%s\n' "$actual" | sha256sum | cut -c1-16)"
  elif [[ -e "$sudoers_dir/$UNIT_PREFIX-units" ]]; then add_row 'sudoers' "sha256 $expected" 'not readable' UNKNOWN
  else add_row 'sudoers' "sha256 $expected" 'missing'; fi
}

compare_rendered() {
  local check="$1" template="$2" destination="$3" rendered
  rendered="$(mktemp)"
  if [[ -z "$UI_HOST" || -z "$CC_HOST" || -z "$GATEKEEPER_ADDRESS" ]]; then add_row "$check" 'rendered template' 'needs --ui-host, --cc-host and --gatekeeper' UNKNOWN; rm -f -- "$rendered"; return; fi
  render_node_template "$template" "$rendered"
  if [[ ! -e "$destination" ]]; then add_row "$check" 'matches the template' 'missing'
  elif cmp -s -- "$rendered" "$destination" || [[ "$(read_node_file "$destination" | sha256sum)" == "$(sha256sum < "$rendered")" ]]; then add_row "$check" 'matches the template' 'matches the template'
  else add_row "$check" 'matches the template' 'differs'; fi
  rm -f -- "$rendered"
}

check_pools() {
  if [[ "$NODE_ROLE" == primary ]]; then
    compare_rendered 'pool.php-fpm' "$root/deploy/production/node/xcrawler-fpm.conf" "$fpm_dir/$UNIT_PREFIX.conf"
    compare_rendered 'site.nginx' "$root/deploy/production/node/xcrawler.nginx.conf" "$nginx_dir/$UNIT_PREFIX"
    if [[ -L "$nginx_enabled/$UNIT_PREFIX" && "$(readlink -f "$nginx_enabled/$UNIT_PREFIX")" == "$(readlink -f "$nginx_dir/$UNIT_PREFIX")" ]]; then add_row 'site.nginx-enabled' 'link to the site' 'link to the site'
    elif [[ -L "$nginx_enabled/$UNIT_PREFIX" ]]; then add_row 'site.nginx-enabled' 'link to the site' 'links elsewhere'
    else add_row 'site.nginx-enabled' 'link to the site' 'missing'; fi
  else
    add_row 'pool.php-fpm' 'not installed on a worker' "$([[ -e "$fpm_dir/$UNIT_PREFIX.conf" ]] && echo present || echo 'not installed on a worker')"
  fi
}

check_ca() {
  local verify host
  verify="$(env_value ELASTICSEARCH_VERIFY_SSL || true)" host="$(env_value ELASTICSEARCH_HOST || true)"
  if [[ "${verify,,}" != true && "$verify" != 1 ]] || [[ "$host" != https://* ]]; then add_row 'es.ca-trust' 'not required' 'not required' SKIP; return; fi
  if [[ -f "$ca_dir/$UNIT_PREFIX.crt" ]]; then add_row 'es.ca-trust' "$UNIT_PREFIX.crt installed" "$UNIT_PREFIX.crt installed"
  else add_row 'es.ca-trust' "$UNIT_PREFIX.crt installed" 'missing'; fi
}

check_scheduler_dropin() {
  local dropin="$unit_dir/$UNIT_PREFIX-scheduler.service.d/worker-role.conf" expected actual
  expected="$(printf '[Unit]\nConditionPathExists=%s/shared/primary-role' "$TARGET_DIR")"
  if [[ "$NODE_ROLE" == worker ]]; then
    if [[ -f "$dropin" ]]; then actual="$(cat "$dropin")"; else actual='missing'; fi
    add_row 'scheduler.worker-dropin' "primary-role condition" "$([[ "$actual" == "$expected" ]] && echo 'primary-role condition' || echo "$([[ "$actual" == missing ]] && echo missing || echo differs)")"
  else
    add_row 'scheduler.worker-dropin' 'absent on a primary' "$([[ -e "$dropin" ]] && echo present || echo 'absent on a primary')"
  fi
}

env_value() { # the value of KEY in the node env, without quotes; empty when absent
  local line key="$1"
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "${line%%=*}" == "$key" ]] || continue
    line="${line#*=}"
    if [[ "$line" == \"*\" ]]; then
      # The wizard writes double quoted values with \\, \" and \$ escaped; undo exactly that, as data.
      line="${line:1:${#line}-2}"
      line="${line//\\\$/\$}"; line="${line//\\\"/\"}"; line="${line//\\\\/\\}"
    elif [[ "$line" == \'*\' ]]; then line="${line:1:${#line}-2}"; fi
    printf '%s' "$line"; return 0
  done <<< "$env_content"
  return 1
}

load_env() {
  env_loaded=1
  env_content="$(read_node_file "$TARGET_DIR/shared/.env")" || env_loaded=0
}

check_env() {
  local key missing=()
  if (( ! env_loaded )); then add_row 'env.keys' 'required keys present' 'env not readable' UNKNOWN; return; fi
  while IFS= read -r key; do
    [[ -n "$(env_value "$key" || true)" ]] || missing+=("$key")
  done < <({ echo APP_KEY; jq -r '(.options[] | select(.env == true and .required == true) | .key), (.services[] | select(.optional | not) | .fields[] | select((.setting == null or .env == true) and .required == true) | .key)' "$manifest"; })
  if (( ${#missing[@]} )); then add_row 'env.keys' 'required keys present' "missing: ${missing[*]}"; else add_row 'env.keys' 'required keys present' 'required keys present'; fi
}

check_release_layout() {
  local current="$TARGET_DIR/current" target
  if [[ -L "$current" ]]; then target="$(readlink -f "$current")"; else target=''; fi
  if [[ "$target" == "$TARGET_DIR"/releases/* && -d "$target" ]]; then add_row 'release.current' 'symlink into releases/' 'symlink into releases/'
  else add_row 'release.current' 'symlink into releases/' "$([[ -e "$current" ]] && echo 'not a release symlink' || echo missing)"; fi
  if [[ -L "$current/.env" && "$(readlink -f "$current/.env")" == "$(readlink -f "$TARGET_DIR/shared/.env")" ]]; then add_row 'release.env-link' 'current/.env -> shared/.env' 'current/.env -> shared/.env'
  else add_row 'release.env-link' 'current/.env -> shared/.env' 'not linked'; fi
  if [[ -f "$TARGET_DIR/shared/.env" ]]; then add_row 'release.env-mode' '640' "$(stat -c '%a' "$TARGET_DIR/shared/.env")"; else add_row 'release.env-mode' '640' 'missing'; fi
}

check_probes() {
  local timezone acl user
  if (( ! probe )); then
    add_row 'db.timezone' 'UTC' 'not probed (use --probe)' SKIP
    add_row 'redis.acl' 'the env user' 'not probed (use --probe)' SKIP
    return
  fi
  if (( ! env_loaded )); then add_row 'db.timezone' 'UTC' 'env not readable' UNKNOWN; add_row 'redis.acl' 'the env user' 'env not readable' UNKNOWN; return; fi
  # Credentials travel in the environment of the probe, never in its arguments.
  if timezone="$(PGPASSWORD="$(env_value DB_PASSWORD || true)" PGSSLMODE="$(env_value DB_SSLMODE || echo prefer)" psql -Atq -h "$(env_value DB_HOST || true)" -p "$(env_value DB_PORT || echo 5432)" -U "$(env_value DB_USERNAME || true)" -d "$(env_value DB_DATABASE || true)" -c 'SHOW TimeZone' 2>/dev/null)"; then
    add_row 'db.timezone' 'UTC' "$timezone"
  else add_row 'db.timezone' 'UTC' 'database unreachable' UNKNOWN; fi
  user="$(env_value REDIS_USERNAME || true)"
  if acl="$(REDISCLI_AUTH="$(env_value REDIS_PASSWORD || true)" redis-cli -h "$(env_value REDIS_HOST || true)" -p "$(env_value REDIS_PORT || echo 6379)" --user "${user:-default}" ACL WHOAMI 2>/dev/null)"; then
    add_row 'redis.acl' "${user:-default}" "$acl"
  else add_row 'redis.acl' "${user:-default}" 'redis unreachable' UNKNOWN; fi
}

env_content='' env_loaded=0
load_env
check_users
check_directories
check_units
check_sudoers
check_pools
check_ca
check_scheduler_dropin
check_env
check_release_layout
check_probes

differences=0 unknown=0 matched=0
for status in "${statuses[@]}"; do
  case "$status" in DIFF) differences=$((differences + 1)) ;; UNKNOWN) unknown=$((unknown + 1)) ;; OK) matched=$((matched + 1)) ;; esac
done
if (( json )); then
  printf '%s\n' "${rows[@]}" | jq -R -s --arg host "$(hostname)" --arg role "$NODE_ROLE" --argjson differences "$differences" --argjson unknown "$unknown" --argjson matched "$matched" '
    {host: $host, role: $role,
     rows: (split("\n") | map(select(length > 0) | split("\t") | {check: .[0], expected: .[1], actual: .[2], status: .[3]})),
     summary: {matched: $matched, differences: $differences, unknown: $unknown}}'
else
  { printf 'CHECK\tEXPECTED\tACTUAL\tSTATUS\n'; printf '%s\n' "${rows[@]}"; } | awk -F'\t' '{ for (i = 1; i <= NF; i++) { cell[NR, i] = $i; if (length($i) > width[i]) width[i] = length($i) } rowsSeen = NR } END { for (r = 1; r <= rowsSeen; r++) { line = ""; for (i = 1; i <= 4; i++) line = line sprintf("%-" width[i] "s  ", cell[r, i]); sub(/ +$/, "", line); print line } }'
  printf '\nParity on %s (%s): %d match, %d differ, %d undecided\n' "$(hostname)" "$NODE_ROLE" "$matched" "$differences" "$unknown"
fi
if (( differences )); then exit 1; elif (( unknown )); then exit 3; fi
exit 0

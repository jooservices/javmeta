#!/usr/bin/env bash
# The vmtools role: installs the browser host services (FlareSolverr, the CrawlerX Playwright fetch server, the node
# exporter textfile directory, the 45-minute watchdog with its timer, the egress probe). Dry run by default, idempotent.
#   vmtools.sh [--apply] --crawlerx DIR [--user NAME] [--max-concurrency N] [--prefix DIR] [--json]
# --crawlerx is the CrawlerX package directory of a release (vendor/jooservices/crawlerx); --prefix installs into a
# disposable namespace instead of the host (no root, no systemd). Exit codes: 0 done or nothing to do, 1 a step failed, 2 usage.
set -Eeuo pipefail
set +x
umask 022
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
kit="$root/deploy/vmtools"
config="$kit/vmtools.json"

usage() { printf 'Usage: %s [--apply] --crawlerx DIR [--user NAME] [--max-concurrency N] [--prefix DIR] [--json]\n' "${0##*/}" >&2; }
die_usage() { printf 'vmtools: %s\n' "$1" >&2; usage; exit 2; }
fail() { printf 'vmtools: %s\n' "$1" >&2; exit 1; }
conf() { jq -er "$1" "$config"; }

command -v jq >/dev/null || die_usage 'jq is required'
apply=0 json=0 prefix='' crawlerx='' user="$(conf .browser_user)" concurrency="$(conf .max_concurrency)"
while (( $# )); do
  case "$1" in
    --apply) apply=1; shift ;;
    --crawlerx) crawlerx="${2:?}"; shift 2 ;;
    --user) user="${2:?}"; shift 2 ;;
    --max-concurrency) concurrency="${2:?}"; shift 2 ;;
    --prefix) prefix="${2:?}"; shift 2 ;;
    --json) json=1; shift ;;
    --help|-h) usage; exit 0 ;;
    *) die_usage "unknown option: $1" ;;
  esac
done
[[ "$user" =~ ^[a-z_][a-z0-9_-]*$ && "$user" != root ]] || die_usage '--user must be a non-root account name'
[[ "$concurrency" =~ ^[1-9][0-9]*$ ]] || die_usage '--max-concurrency must be a positive integer'
[[ -n "$crawlerx" && -d "$crawlerx/scripts" ]] || die_usage '--crawlerx must be the CrawlerX package directory (with scripts/)'
[[ -z "$prefix" || "$prefix" == /* ]] || die_usage '--prefix must be an absolute directory'
if (( apply )) && [[ -z "$prefix" && "$EUID" != 0 ]]; then die_usage 'run --apply as root (or into a disposable --prefix)'; fi

# Paths: every absolute path of the host lives under the prefix of a disposable namespace.
host_path() { printf '%s%s' "$prefix" "${1//@BROWSER_USER@/$user}"; }
flaresolverr_dir="$(host_path "$(conf .paths.flaresolverr_dir)")" fetch_dir="$(host_path "$(conf .paths.fetch_dir)")"
textfile_dir_host="$(conf .paths.textfile_dir)" textfile_dir="$(host_path "$textfile_dir_host")"
bin_dir="$(host_path "$(conf .paths.bin_dir)")" unit_dir="$(host_path "$(conf .paths.unit_dir)")" node_binary="$(conf .paths.node_binary)"
flaresolverr_version="$(conf .flaresolverr.version)"
flaresolverr_url="${VMTOOLS_FLARESOLVERR_URL:-$(conf .flaresolverr.url)}" flaresolverr_sha256="${VMTOOLS_FLARESOLVERR_SHA256:-$(conf .flaresolverr.sha256)}"
changed=0 unchanged=0 steps=()
record() { # STATE WHAT
  steps+=("$1"$'\t'"$2")
  if [[ "$1" == CHANGED || "$1" == WOULD ]]; then changed=$((changed + 1)); else unchanged=$((unchanged + 1)); fi
  (( json )) || printf '%s: %s\n' "$1" "$2"
}
# act WHAT COMMAND...: in a dry run nothing is executed and the step is reported as WOULD.
act() {
  local what="$1"; shift
  if (( apply )); then "$@"; record CHANGED "$what"; else record WOULD "$what"; fi
}
control() {
  if [[ -n "$prefix" ]]; then (( json )) || printf 'UNIT: %s\n' "$*"; else systemctl "$@"; fi
}
render() { # TEMPLATE -> stdout
  local content key value
  content="$(cat "$1")"
  for key in BROWSER_USER FLARESOLVERR_DIR FETCH_DIR NODE_BINARY MAX_CONCURRENCY TEXTFILE_DIR; do
    case "$key" in
      BROWSER_USER) value="$user" ;;
      FLARESOLVERR_DIR) value="${flaresolverr_dir#"$prefix"}" ;;
      FETCH_DIR) value="${fetch_dir#"$prefix"}" ;;
      NODE_BINARY) value="$node_binary" ;;
      MAX_CONCURRENCY) value="$concurrency" ;;
      TEXTFILE_DIR) value="$textfile_dir_host" ;;
    esac
    content="${content//@$key@/$value}"
  done
  [[ "$content" != *@[A-Z_]*@* ]] || fail "unresolved placeholder in $1"
  printf '%s\n' "$content"
}
owned_directory() { # PATH MODE
  if [[ -d "$1" ]]; then record OK "directory $1"; return 0; fi
  act "create directory $1" install -d -m "$2" "$1"
  [[ -n "$prefix" ]] || { (( ! apply )) || chown "$user:$user" "$1" 2>/dev/null || true; }
}
install_file() { # SOURCE DESTINATION MODE WHAT
  local source="$1" destination="$2" mode="$3" what="$4"
  if [[ -f "$destination" ]] && cmp -s -- "$source" "$destination"; then record OK "$what"; return 0; fi
  act "$what" install -D -m "$mode" "$source" "$destination"
  return 1
}

work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT

step_account() {
  if [[ -n "$prefix" ]]; then record OK "account $user (disposable namespace: not checked)"; return; fi
  id -u "$user" >/dev/null 2>&1 || fail "the account $user does not exist"
  record OK "account $user"
}

step_directories() {
  owned_directory "$flaresolverr_dir" 755
  owned_directory "$fetch_dir" 755
  owned_directory "$textfile_dir" 755
  owned_directory "$(host_path /var/lib/xcrawler-egress)" 755
}

step_node_exporter() {
  if [[ -n "$prefix" ]]; then record OK 'node exporter (disposable namespace: not checked)'; return; fi
  if dpkg -s prometheus-node-exporter >/dev/null 2>&1; then record OK 'node exporter installed'
  else act 'install prometheus-node-exporter' apt-get install -y prometheus-node-exporter; fi
}

step_flaresolverr() {
  local binary="$flaresolverr_dir/flaresolverr/flaresolverr" marker="$flaresolverr_dir/VERSION"
  if [[ -x "$binary" && -f "$marker" && "$(cat "$marker")" == "$flaresolverr_version" ]]; then record OK "FlareSolverr $flaresolverr_version"; return; fi
  if (( ! apply )); then record WOULD "install FlareSolverr $flaresolverr_version"; return; fi
  local archive="$work/flaresolverr.tar.gz"
  curl -fsSL --max-time 600 -o "$archive" "$flaresolverr_url" || fail "could not download FlareSolverr from $flaresolverr_url"
  [[ "$(sha256sum "$archive" | cut -d' ' -f1)" == "$flaresolverr_sha256" ]] || fail 'the FlareSolverr archive does not match its checksum; nothing was installed'
  rm -rf -- "$work/flaresolverr-extract"; mkdir -p "$work/flaresolverr-extract"
  tar -xzf "$archive" -C "$work/flaresolverr-extract"
  [[ -x "$work/flaresolverr-extract/flaresolverr/flaresolverr" ]] || fail 'the FlareSolverr archive has no flaresolverr/flaresolverr executable'
  rm -rf -- "$flaresolverr_dir/flaresolverr.new" "$flaresolverr_dir/flaresolverr.old"
  mv -- "$work/flaresolverr-extract/flaresolverr" "$flaresolverr_dir/flaresolverr.new"
  [[ ! -d "$flaresolverr_dir/flaresolverr" ]] || mv -- "$flaresolverr_dir/flaresolverr" "$flaresolverr_dir/flaresolverr.old"
  mv -- "$flaresolverr_dir/flaresolverr.new" "$flaresolverr_dir/flaresolverr"
  rm -rf -- "$flaresolverr_dir/flaresolverr.old"
  printf '%s\n' "$flaresolverr_version" > "$marker"
  [[ -n "$prefix" ]] || chown -R "$user:$user" "$flaresolverr_dir"
  flaresolverr_updated=1
  record CHANGED "install FlareSolverr $flaresolverr_version"
}

step_fetch_server() {
  local file lock_changed=0 script_changed=0 missing=0
  for file in package.json package-lock.json; do [[ -f "$crawlerx/$file" ]] || fail "$crawlerx/$file is missing; the CrawlerX package must ship it"; done
  for file in $(jq -r '.fetch_scripts[]' "$config"); do [[ -f "$crawlerx/scripts/$file" ]] || fail "$crawlerx/scripts/$file is missing"; done
  for file in $(jq -r '.fetch_scripts[]' "$config"); do
    install_file "$crawlerx/scripts/$file" "$fetch_dir/scripts/$file" 644 "fetch server script $file" || script_changed=1
  done
  for file in package.json package-lock.json; do
    install_file "$crawlerx/$file" "$fetch_dir/$file" 644 "fetch server $file" || lock_changed=1
  done
  if [[ -d "$fetch_dir/node_modules" && "$lock_changed" == 0 ]]; then record OK 'fetch server dependencies'
  else
    if (( apply )); then
      (cd "$fetch_dir" && npm ci --omit=dev --no-audit --no-fund) >/dev/null || fail 'npm ci failed'
      (cd "$fetch_dir" && npx --no-install playwright install chromium) >/dev/null || fail 'playwright install chromium failed'
      [[ -n "$prefix" ]] || chown -R "$user:$user" "$fetch_dir"
      record CHANGED 'fetch server dependencies and Chromium'
    else record WOULD 'fetch server dependencies and Chromium'; fi
    missing=1
  fi
  (( script_changed || missing )) && fetch_updated=1
  return 0
}

step_scripts() {
  local file
  for file in $(jq -r '.scripts[]' "$config"); do
    install_file "$kit/$file" "$bin_dir/$file" 755 "script $file" || true
  done
}

step_units() {
  local unit units_changed=0 rendered
  for unit in $(jq -r '.units[]' "$config"); do
    rendered="$work/$unit"
    render "$kit/$unit" > "$rendered"
    install_file "$rendered" "$unit_dir/$unit" 644 "unit $unit" || { units_changed=1; changed_units+=("$unit"); }
  done
  if (( units_changed )) && (( apply )); then control daemon-reload; fi
  for unit in $(jq -r '.enable_now[]' "$config"); do
    if (( apply )); then
      if [[ -n "$prefix" ]]; then
        # A namespace has no systemd to ask: a changed unit is the only reason to (re)start it.
        if printf '%s\n' "${changed_units[@]:-}" | grep -Fxq "$unit"; then control enable --now "$unit"; fi
      elif ! systemctl is-enabled --quiet "$unit" 2>/dev/null || ! systemctl is-active --quiet "$unit" 2>/dev/null; then
        control enable --now "$unit"; record CHANGED "enable and start $unit"
      fi
    fi
  done
  if (( apply )); then
    if (( flaresolverr_updated )) && [[ -z "$prefix" ]]; then control restart flaresolverr.service; record CHANGED 'restart flaresolverr.service (new version)'; fi
    if (( fetch_updated )) && [[ -z "$prefix" ]]; then control restart playwright.service; record CHANGED 'restart playwright.service (new scripts)'; fi
    if (( flaresolverr_updated )) && [[ -n "$prefix" ]]; then control restart flaresolverr.service; fi
    if (( fetch_updated )) && [[ -n "$prefix" ]]; then control restart playwright.service; fi
  fi
}

flaresolverr_updated=0 fetch_updated=0 changed_units=()
step_account
step_directories
step_node_exporter
step_flaresolverr
step_fetch_server
step_scripts
step_units

if (( json )); then
  printf '%s\n' "${steps[@]}" | jq -R -s --argjson apply "$apply" --argjson changed "$changed" --argjson unchanged "$unchanged" \
    '{apply: ($apply == 1), changed: $changed, unchanged: $unchanged, steps: (split("\n") | map(select(length > 0) | split("\t") | {state: .[0], step: .[1]}))}'
else
  printf 'Summary: %s, changed=%d unchanged=%d\n' "$( ((apply)) && echo applied || echo 'dry run, nothing written')" "$changed" "$unchanged"
fi

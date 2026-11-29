#!/usr/bin/env bash
# The vmtools role: installs the browser host services (FlareSolverr, the CrawlerX Playwright fetch server, the node
# exporter textfile directory, the 45-minute watchdog with its timer, the egress probe). Dry run by default, idempotent.
#   vmtools.sh [--apply] --crawlerx DIR [--user NAME] [--max-concurrency N] [--with-embedder] [--prefix DIR] [--json]
# --crawlerx is the CrawlerX package directory of a release (vendor/jooservices/crawlerx); --prefix installs into a
# disposable namespace instead of the host (no root, no systemd). Exit codes: 0 done or nothing to do, 1 a step failed, 2 usage.
set -Eeuo pipefail
set +x
umask 022
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
kit="$root/deploy/vmtools"
config="$kit/vmtools.json"

usage() { printf 'Usage: %s [--apply] --crawlerx DIR [--user NAME] [--max-concurrency N] [--with-embedder] [--prefix DIR] [--json]\n' "${0##*/}" >&2; }
die_usage() { printf 'vmtools: %s\n' "$1" >&2; usage; exit 2; }
fail() { printf 'vmtools: %s\n' "$1" >&2; exit 1; }
conf() { jq -er "$1" "$config"; }

command -v jq >/dev/null || die_usage 'jq is required'
apply=0 json=0 with_embedder=0 prefix='' crawlerx='' user="$(conf .browser_user)" concurrency="$(conf .max_concurrency)"
while (( $# )); do
  case "$1" in
    --apply) apply=1; shift ;;
    --crawlerx) crawlerx="${2:?}"; shift 2 ;;
    --user) user="${2:?}"; shift 2 ;;
    --max-concurrency) concurrency="${2:?}"; shift 2 ;;
    --with-embedder) with_embedder=1; shift ;;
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
  if (( apply )); then "$@" >&2 || fail "failed: $what"; record CHANGED "$what"; else record WOULD "$what"; fi
}
control() {
  if [[ -n "$prefix" ]]; then printf 'UNIT: %s\n' "$*" >&2; else systemctl "$@"; fi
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
  # The account's own primary group: it need not carry the name of the account.
  [[ -n "$prefix" ]] || { (( ! apply )) || chown "$user:" "$1" || fail "could not hand $1 to $user"; }
}
# install_file SOURCE DESTINATION MODE WHAT: sets file_changed to 1 when the file was (or would be) written; a failure stops the run.
file_changed=0
install_file() {
  local source="$1" destination="$2" mode="$3" what="$4"
  file_changed=0
  if [[ -f "$destination" ]] && cmp -s -- "$source" "$destination"; then record OK "$what"; return 0; fi
  act "$what" install -D -m "$mode" "$source" "$destination"
  file_changed=1
}
# Work done as the service account, so that browsers and modules land where its services look for them.
as_user() {
  if [[ -n "$prefix" ]]; then "$@"; else runuser -u "$user" -- "$@"; fi
}
state_dir="$(host_path /var/lib/xcrawler-vmtools)"
# A restart that is due survives a failed run: it is cleared only after the service restarted.
mark_pending() { (( ! apply )) || { install -d -m 755 "$state_dir"; : > "$state_dir/pending-$1"; }; }
clear_pending() { rm -f -- "$state_dir/pending-$1"; }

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
  [[ -n "$prefix" ]] || chown -R "$user:" "$flaresolverr_dir"
  flaresolverr_updated=1
  mark_pending flaresolverr
  record CHANGED "install FlareSolverr $flaresolverr_version"
}

step_fetch_server() {
  local file lock_changed=0 script_changed=0 missing=0 wanted installed='' marker="$fetch_dir/.dependencies-installed" scripts
  for file in package.json package-lock.json; do [[ -f "$crawlerx/$file" ]] || fail "$crawlerx/$file is missing; the CrawlerX package must ship it"; done
  [[ -f "$crawlerx/scripts/fetch-server.mjs" ]] || fail "$crawlerx/scripts/fetch-server.mjs is missing"
  # Every module of the scripts directory: the entry point imports the others, so a fixed list would go stale.
  mapfile -t scripts < <(cd "$crawlerx/scripts" && ls -1 -- *.mjs)
  for file in "${scripts[@]}"; do
    install_file "$crawlerx/scripts/$file" "$fetch_dir/scripts/$file" 644 "fetch server script $file"
    (( ! file_changed )) || script_changed=1
  done
  for file in package.json package-lock.json; do
    install_file "$crawlerx/$file" "$fetch_dir/$file" 644 "fetch server $file"
    (( ! file_changed )) || lock_changed=1
  done
  wanted="$(sha256sum "$crawlerx/package-lock.json" | cut -d' ' -f1)"
  [[ ! -f "$marker" ]] || installed="$(cat "$marker")"
  # The marker is written only after the modules and Chromium are both installed, so a failed retry starts again.
  if [[ -d "$fetch_dir/node_modules" && "$installed" == "$wanted" ]]; then record OK 'fetch server dependencies and Chromium'
  else
    if (( apply )); then
      [[ -n "$prefix" ]] || chown -R "$user:" "$fetch_dir" || fail "could not hand $fetch_dir to $user"
      rm -f -- "$marker"
      (cd "$fetch_dir" && as_user npm ci --omit=dev --no-audit --no-fund) >&2 || fail 'npm ci failed'
      (cd "$fetch_dir" && as_user npx --no-install playwright install chromium) >&2 || fail 'playwright install chromium failed'
      printf '%s\n' "$wanted" > "$marker"
      [[ -n "$prefix" ]] || chown "$user:" "$marker" || true
      record CHANGED 'fetch server dependencies and Chromium'
    else record WOULD 'fetch server dependencies and Chromium'; fi
    missing=1
  fi
  if (( script_changed || missing )); then fetch_updated=1; mark_pending playwright; fi
  return 0
}

# The shared embedding service: its code, its own account, its virtual environment and its unit (see embedder/).
step_embedder() {
  (( with_embedder )) || return 0
  local source="$root/embedder" app="$(host_path /opt/embedder)/app" venv="$(host_path /opt/embedder)/venv" file wanted installed='' marker code_changed=0
  marker="$(host_path /opt/embedder)/.dependencies-installed"
  [[ -d "$source/embedder_service" && -f "$source/requirements.production.txt" ]] || fail "$source/embedder_service and requirements.production.txt are missing"
  if [[ -n "$prefix" ]]; then record OK 'account embedder (disposable namespace: not checked)'
  else
    # The unit names both the user and the group, so each is made on its own when it is missing.
    if getent group embedder >/dev/null 2>&1; then record OK 'group embedder'; else act 'create the embedder group' groupadd --system embedder; fi
    if id -u embedder >/dev/null 2>&1; then record OK 'account embedder'
    else act 'create the embedder account' useradd --system --gid embedder --home-dir /var/lib/embedder --shell /usr/sbin/nologin embedder; fi
  fi
  # The code belongs to root: the service account can read it and cannot change it.
  for file in "$app" "$app/embedder_service" "$venv"; do
    if [[ -d "$file" ]]; then record OK "directory $file"; else act "create directory $file" install -d -m 755 "$file"; fi
  done
  for file in "$source"/embedder_service/*.py; do
    install_file "$file" "$app/embedder_service/${file##*/}" 644 "embedder module ${file##*/}"
    (( ! file_changed )) || code_changed=1
  done
  wanted="$(sha256sum "$source/requirements.production.txt" | cut -d' ' -f1)"
  [[ ! -f "$marker" ]] || installed="$(cat "$marker")"
  if [[ -x "$venv/bin/python" && -x "$venv/bin/pip" && "$installed" == "$wanted" ]]; then record OK 'embedder virtual environment'
  elif (( apply )); then
    # An environment whose pip bootstrap failed has a python and no pip: it is made again, a complete one is left alone.
    { [[ -x "$venv/bin/python" && -x "$venv/bin/pip" ]] || python3 -m venv "$venv" >&2; } || fail 'could not create the embedder virtual environment'
    rm -f -- "$marker"
    # The CPU build of PyTorch first (the default wheel pulls the CUDA libraries), then the rest.
    "$venv/bin/pip" install --no-cache-dir --index-url https://download.pytorch.org/whl/cpu 'torch==2.15.0+cpu' >&2 || fail 'could not install PyTorch'
    "$venv/bin/pip" install --no-cache-dir -r "$source/requirements.production.txt" >&2 || fail 'could not install the embedder requirements'
    printf '%s\n' "$wanted" > "$marker"
    record CHANGED 'embedder virtual environment'
    code_changed=1
  else record WOULD 'embedder virtual environment'; fi
  if (( code_changed )); then embedder_updated=1; mark_pending embedder; fi
}

step_scripts() {
  local file
  for file in $(jq -r '.scripts[]' "$config"); do
    install_file "$kit/$file" "$bin_dir/$file" 755 "script $file"
  done
}

# The hand-built host runs the browser service as its own crawlerx-fetch.service; the role owns it as an alias of playwright.service.
retire_legacy_fetch_unit() {
  local legacy="$unit_dir/crawlerx-fetch.service" new="$unit_dir/playwright.service" stamp
  if [[ ! -e "$legacy" && ! -L "$legacy" ]]; then record OK 'no hand-built crawlerx-fetch.service'; return; fi
  if [[ -L "$legacy" && "$(readlink -f "$legacy")" == "$(readlink -f "$new")" ]]; then record OK 'crawlerx-fetch.service is the alias of playwright.service'; return; fi
  stamp="$(date +%Y%m%d%H%M%S)"
  retire() {
    control disable --now crawlerx-fetch.service >&2 || true
    mv -- "$legacy" "$legacy.retired-$stamp"
    [[ ! -d "$legacy.d" ]] || mv -- "$legacy.d" "$legacy.d.retired-$stamp"
    control daemon-reload
  }
  act 'retire the hand-built crawlerx-fetch.service (kept as .retired-*)' retire
}

step_units() {
  local unit units_changed=0 rendered started=() svc existed new_units=()
  for unit in "${unit_names[@]}"; do
    rendered="$work/$unit"
    render "$kit/$unit" > "$rendered"
    existed=0; [[ ! -f "$unit_dir/$unit" ]] || existed=1
    install_file "$rendered" "$unit_dir/$unit" 644 "unit $unit"
    if (( file_changed )); then units_changed=1; changed_units+=("$unit"); (( existed )) || new_units+=("$unit"); fi
  done
  # A changed unit changes how its process runs (the account, the concurrency, the paths): the process has to restart.
  if printf '%s\n' "${changed_units[@]:-}" | grep -Fxq flaresolverr.service; then flaresolverr_updated=1; mark_pending flaresolverr; fi
  if printf '%s\n' "${changed_units[@]:-}" | grep -Fxq playwright.service; then fetch_updated=1; mark_pending playwright; fi
  if printf '%s\n' "${changed_units[@]:-}" | grep -Fxq embedder.service; then embedder_updated=1; mark_pending embedder; fi
  retire_legacy_fetch_unit
  if (( units_changed )) && (( apply )); then control daemon-reload >&2; fi
  for unit in "${enable_names[@]}"; do
    if (( ! apply )); then continue; fi
    if [[ -n "$prefix" ]]; then
      # A namespace has no systemd to ask: a unit that is new is the only one to enable and start; a changed one restarts below.
      if printf '%s\n' "${new_units[@]:-}" | grep -Fxq "$unit"; then control enable --now "$unit"; started+=("$unit"); fi
    elif ! systemctl is-enabled --quiet "$unit" 2>/dev/null || ! systemctl is-active --quiet "$unit" 2>/dev/null; then
      active_before=0; ! systemctl is-active --quiet "$unit" 2>/dev/null || active_before=1
      control enable --now "$unit" >&2 || fail "could not enable $unit"; record CHANGED "enable and start $unit"
      # `enable --now` starts a unit that was stopped; it does not restart one that was already running the old files.
      (( active_before )) || started+=("$unit")
    fi
  done
  if (( apply )); then
    for svc in flaresolverr playwright embedder; do
      local flag=flaresolverr_updated
      [[ "$svc" != playwright ]] || flag=fetch_updated
      [[ "$svc" != embedder ]] || flag=embedder_updated
      (( ${!flag} )) || continue
      [[ "$svc" != embedder ]] || (( with_embedder )) || continue
      # A service that was started just now already runs the new files.
      if ! printf '%s\n' "${started[@]:-}" | grep -Fxq "$svc.service"; then
        control restart "$svc.service" >&2 || fail "could not restart $svc.service"
        [[ -n "$prefix" ]] || record CHANGED "restart $svc.service"
      fi
      clear_pending "$svc"
    done
  fi
}

flaresolverr_updated=0 fetch_updated=0 embedder_updated=0 changed_units=()
unit_names=($(jq -r '.units[]' "$config")) enable_names=($(jq -r '.enable_now[]' "$config"))
(( ! with_embedder )) || { unit_names+=(embedder.service); enable_names+=(embedder.service); }
[[ ! -e "$state_dir/pending-flaresolverr" ]] || flaresolverr_updated=1
[[ ! -e "$state_dir/pending-playwright" ]] || fetch_updated=1
[[ ! -e "$state_dir/pending-embedder" ]] || embedder_updated=1
step_account
step_directories
step_node_exporter
step_flaresolverr
step_fetch_server
step_embedder
step_scripts
step_units

if (( json )); then
  printf '%s\n' "${steps[@]}" | jq -R -s --argjson apply "$apply" --argjson changed "$changed" --argjson unchanged "$unchanged" \
    '{apply: ($apply == 1), changed: $changed, unchanged: $unchanged, steps: (split("\n") | map(select(length > 0) | split("\t") | {state: .[0], step: .[1]}))}'
else
  printf 'Summary: %s, changed=%d unchanged=%d\n' "$( ((apply)) && echo applied || echo 'dry run, nothing written')" "$changed" "$unchanged"
fi

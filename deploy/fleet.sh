#!/usr/bin/env bash
# Operator tool for a fleet of XCrawler hosts described in a private fleet file.
#   fleet.sh validate --fleet FILE [--host NAME]... [--probe] [--json]   read-only parity of every host
#   fleet.sh status   --fleet FILE [--host NAME]... [--json]             read-only release status of every host
#   fleet.sh deploy   --fleet FILE --ref REF [--apply] [--host NAME]... [--tolerance PERCENT] [--minutes M] [--settle SECONDS] [--json]
#   fleet.sh rollback --fleet FILE --host NAME... [--apply] [--json]
# deploy and rollback only print their plan unless --apply is given (no connection is made then).
# Exit codes: 0 clean or done, 1 differences, or a failed gate (the host was rolled back and the rollout stopped), 2 usage or fleet file
# error, 3 a check or gate could not be decided (the rollout stopped, nothing was rolled back), 4 a host could not be reached,
# 5 a rollback failed (the host needs a manual look).
set -Eeuo pipefail
set +x
umask 077
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
ssh_options=(-o BatchMode=yes -o ConnectTimeout=10 -o StrictHostKeyChecking=yes)

usage() { printf 'Usage: %s validate|status|deploy|rollback --fleet FILE [--host NAME]... [--ref REF] [--apply] [--probe] [--tolerance P] [--minutes M] [--settle S] [--json]\n' "${0##*/}" >&2; }
die_usage() { printf 'fleet: %s\n' "$1" >&2; usage; exit 2; }

load_fleet() {
  local file="$1"
  command -v jq >/dev/null || die_usage 'jq is required'
  [[ -f "$file" && ! -L "$file" ]] || die_usage "fleet file not found: $file"
  # The file names hosts, users and paths: keep it private, like every answers file.
  [[ "$(stat -c '%a' "$file")" =~ ^[0-7]00$ ]] || die_usage "fleet file must not be readable by group or others: $file"
  jq -e '(.hosts | type == "array" and length > 0) and all(.hosts[]; (.name | type == "string") and (.ssh | type == "string") and (.target | type == "string") and (.service_user | type == "string") and (.role | IN("primary", "worker")))' "$file" >/dev/null \
    || die_usage 'fleet file needs hosts[] with name, ssh, role (primary|worker), target and service_user'
  jq -e '[.hosts[].name] | length == (unique | length)' "$file" >/dev/null || die_usage 'host names must be unique'
  jq -e 'all(.hosts[]; (.ssh | test("^[A-Za-z0-9_.@-]+$")) and (.name | test("^[A-Za-z0-9_.-]+$")))' "$file" >/dev/null || die_usage 'host names and ssh targets may only contain letters, digits, . _ @ -'
  # The same constraints deploy/parity.sh applies, so a bad entry is a usage error here and not an unreachable host.
  jq -e 'all(.hosts[]; (.target | test("^/[a-zA-Z0-9_./-]+$") and . != "/") and (.service_user | test("^[a-z_][a-z0-9_-]*$") and . != "root") and ((.unit_prefix // "x") | test("^[a-zA-Z0-9_-]+$")) and ((.php_binary // "/x") | test("^/[a-zA-Z0-9_./+-]+$")) and ((.embedder_port // 1 | tostring) | test("^[0-9]{1,5}$")) and all((.fpm_unit, .nginx_unit, .exporter_unit); (. // "x") | test("^[a-zA-Z0-9_@.-]+$")))' "$file" >/dev/null \
    || die_usage 'a host entry has an invalid target, service_user, unit_prefix, php_binary, embedder_port or unit name'
}

# Aligns tab separated rows into columns.
align() {
  awk -F'\t' '{ for (i = 1; i <= NF; i++) { cell[NR, i] = $i; if (length($i) > width[i]) width[i] = length($i) } seen = NR; columns = NF } END { for (r = 1; r <= seen; r++) { line = ""; for (i = 1; i <= columns; i++) line = line sprintf("%-" width[i] "s  ", cell[r, i]); sub(/ +$/, "", line); print line } }'
}

# The parity script travels to the host as a stream and runs from a private temporary directory that is removed after.
remote_parity() {
  local entry="$1" host target user role prefix ui cc gate php bind port
  host="$(jq -r '.ssh' <<< "$entry")" target="$(jq -r '.target' <<< "$entry")" user="$(jq -r '.service_user' <<< "$entry")" role="$(jq -r '.role' <<< "$entry")"
  prefix="$(jq -r '.unit_prefix // empty' <<< "$entry")" ui="$(jq -r '.ui_host // empty' <<< "$entry")" cc="$(jq -r '.cc_host // empty' <<< "$entry")" gate="$(jq -r '.gatekeeper // empty' <<< "$entry")"
  local -a args=(--target "$target" --service-user "$user" --role "$role")
  [[ -z "$prefix" ]] || args+=(--unit-prefix "$prefix")
  [[ -z "$ui" ]] || args+=(--ui-host "$ui")
  [[ -z "$cc" ]] || args+=(--cc-host "$cc")
  [[ -z "$gate" ]] || args+=(--gatekeeper "$gate")
  php="$(jq -r '.php_binary // empty' <<< "$entry")" bind="$(jq -r '.embedder_bind // empty' <<< "$entry")" port="$(jq -r '.embedder_port // empty' <<< "$entry")"
  [[ -z "$php" ]] || args+=(--php-binary "$php")
  [[ -z "$bind" ]] || args+=(--embedder-bind "$bind")
  [[ -z "$port" ]] || args+=(--embedder-port "$port")
  (( ! probe )) || args+=(--probe)
  args+=(--json)
  local quoted
  quoted="$(printf '%q ' "${args[@]}")"
  tar -C "$root" -c deploy/parity.sh deploy/manifest.json deploy/lib/node-template.sh deploy/production/node \
    | ssh "${ssh_options[@]}" "$host" "d=\$(mktemp -d) && trap 'rm -rf \"\$d\"' EXIT && tar -x -C \"\$d\" && bash \"\$d/deploy/parity.sh\" $quoted"
}

validate() {
  local fleet="$1" count entry name report code worst=0 results=()
  count="$(jq '.hosts | length' "$fleet")"
  for ((i = 0; i < count; i++)); do
    entry="$(jq -c ".hosts[$i]" "$fleet")"
    name="$(jq -r '.name' <<< "$entry")"
    if (( ${#only[@]} )) && ! printf '%s\n' "${only[@]}" | grep -Fxq "$name"; then continue; fi
    set +e
    report="$(remote_parity "$entry" 2>/dev/null)"
    code=$?
    set -e
    case "$code" in
      0|1|3) ;;
      *) code=4; report='{}' ;;
    esac
    if ! jq -e . <<< "$report" >/dev/null 2>&1; then report='{}'; code=4; fi
    results+=("$(jq -c --arg name "$name" --argjson code "$code" '{name: $name, exit: $code, report: .}' <<< "$report")")
    # Precedence of the overall exit code: unreachable (4), then differences (1), then undecided (3).
    case "$code" in
      4) worst=4 ;;
      1) (( worst == 4 )) || worst=1 ;;
      3) (( worst != 0 )) || worst=3 ;;
    esac
  done
  (( ${#results[@]} )) || die_usage 'no host selected'
  if (( json )); then
    printf '%s\n' "${results[@]}" | jq -s '{hosts: ., summary: {clean: ([.[] | select(.exit == 0)] | length), differences: ([.[] | select(.exit == 1)] | length), undecided: ([.[] | select(.exit == 3)] | length), unreachable: ([.[] | select(.exit == 4)] | length)}}'
  else
    local item
    for item in "${results[@]}"; do
      printf '== %s ==\n' "$(jq -r '.name' <<< "$item")"
      if [[ "$(jq -r '.exit' <<< "$item")" == 4 ]]; then printf 'host could not be reached or the check failed to run\n\n'; continue; fi
      jq -r '(["CHECK","EXPECTED","ACTUAL","STATUS"] | @tsv), (.report.rows[] | [.check, .expected, .actual, .status] | @tsv)' <<< "$item" \
        | align
      printf '\n'
    done
    {
      printf 'HOST\tMATCH\tDIFFER\tUNDECIDED\tSTATE\n'
      for item in "${results[@]}"; do
        jq -r '[.name, (.report.summary.matched // "-"), (.report.summary.differences // "-"), (.report.summary.unknown // "-"), (if .exit == 0 then "clean" elif .exit == 1 then "differences" elif .exit == 3 then "undecided" else "unreachable" end)] | @tsv' <<< "$item"
      done
    } | align
  fi
  return "$worst"
}


# deploy needs to know where each host gets its release from, unless the host brings its own deploy command.
load_deploy_entries() {
  jq -e 'all(.hosts[]; (.deploy_command // null) != null or ((.repo_url // "" | test("^[A-Za-z0-9._@:/~-]+$")) and (.answers // "" | test("^/[A-Za-z0-9_./~-]+$"))))' "$1" >/dev/null \
    || die_usage 'every host needs repo_url and answers (an absolute path on the host), or a deploy_command'
  jq -e 'all(.hosts[]; ((.install_flags // []) | type == "array" and all(.[]; test("^--[a-z-]+$"))))' "$1" >/dev/null || die_usage 'install_flags must be a list of --flags'
}

# Runs one node-ops command on a host; the script travels as a stream and runs from a private temporary directory.
remote_ops() { # ENTRY COMMAND ARGS...
  local entry="$1" operation="$2" host target user role prefix quoted value field
  shift 2
  host="$(jq -r '.ssh' <<< "$entry")" target="$(jq -r '.target' <<< "$entry")" user="$(jq -r '.service_user' <<< "$entry")" role="$(jq -r '.role' <<< "$entry")"
  prefix="$(jq -r '.unit_prefix // empty' <<< "$entry")"
  local -a args=("$operation" --target "$target" --service-user "$user" --role "$role")
  [[ -z "$prefix" ]] || args+=(--unit-prefix "$prefix")
  # The values the host was installed with: its own PHP binary and unit names, not the manifest defaults.
  for field in php_binary:--php-binary fpm_unit:--fpm-unit nginx_unit:--nginx-unit exporter_unit:--exporter-unit; do
    value="$(jq -r --arg f "${field%%:*}" '.[$f] // empty' <<< "$entry")"
    [[ -z "$value" ]] || args+=("${field##*:}" "$value")
  done
  args+=("$@")
  quoted="$(printf '%q ' "${args[@]}")"
  tar -C "$root" -c deploy/node-ops.sh deploy/manifest.json \
    | ssh "${ssh_options[@]}" "$host" "d=\$(mktemp -d) && trap 'rm -rf \"\$d\"' EXIT && tar -x -C \"\$d\" && bash \"\$d/deploy/node-ops.sh\" $quoted"
}

# The release step on a host: the installer of a fresh clone of the ref, with the private answers that stay on the host.
remote_deploy() { # ENTRY REF
  local entry="$1" ref="$2" host repo answers command flags script
  host="$(jq -r '.ssh' <<< "$entry")"
  command="$(jq -r '.deploy_command // empty' <<< "$entry")"
  if [[ -n "$command" ]]; then ssh "${ssh_options[@]}" "$host" "export REF=$(printf '%q' "$ref"); $command"; return; fi
  repo="$(jq -r '.repo_url' <<< "$entry")" answers="$(jq -r '.answers' <<< "$entry")"
  flags="$(jq -r '(.install_flags // []) | map(@sh) | join(" ")' <<< "$entry")"
  script="set -e; d=\$(mktemp -d); trap 'rm -rf \"\$d\"' EXIT; git clone --quiet --no-checkout -- $(printf '%q' "$repo") \"\$d/repo\"; git -C \"\$d/repo\" fetch --quiet origin -- $(printf '%q' "$ref"); git -C \"\$d/repo\" checkout --quiet --detach FETCH_HEAD; bash \"\$d/repo/deploy/install.sh\" --non-interactive --config $(printf '%q' "$answers") --ref $(printf '%q' "$ref") --apply $flags"
  ssh "${ssh_options[@]}" "$host" "$script"
}

selected() { # ENTRY NAME -> true when the host is selected
  (( ${#only[@]} == 0 )) || printf '%s\n' "${only[@]}" | grep -Fxq "$1"
}

# Exits 2 when a --host is not in the fleet file.
check_selection() {
  local fleet="$1" name
  for name in "${only[@]}"; do
    jq -e --arg n "$name" '.hosts | any(.name == $n)' "$fleet" >/dev/null || die_usage "host not in the fleet file: $name"
  done
}

emit_rollout() { # JSON LINES on stdin of results -> table or json
  local results=("$@") item
  if (( json )); then
    printf '%s\n' "${results[@]}" | jq -s --arg ref "$ref" --arg stopped "${stopped_at:-}" '{ref: $ref, stopped_at: (if $stopped == "" then null else $stopped end), hosts: .}'
  else
    { printf 'HOST\tSTATE\tDETAIL\n'
      for item in "${results[@]}"; do jq -r '[.name, .state, (.detail // "")] | @tsv' <<< "$item"; done
    } | align
  fi
}

# The overall exit code keeps the most urgent outcome: a rollback that failed (5), an unreachable host (4), a failed gate (1), an undecided one (3).
worse() { # CURRENT NEW -> the code to keep
  local order=(5 4 1 3 0) code
  for code in "${order[@]}"; do if [[ "$1" == "$code" || "$2" == "$code" ]]; then printf '%s' "$code"; return; fi; done
  printf '%s' "$2"
}

host_result() { # NAME STATE DETAIL [GATES-JSON]
  jq -nc --arg name "$1" --arg state "$2" --arg detail "$3" --argjson gates "${4:-null}" '{name: $name, state: $state, detail: $detail} + (if $gates == null then {} else {gates: $gates} end)'
}

deploy() {
  local fleet="$1" count entry name info baseline gates code worst=0 results=() stopped_at='' i
  count="$(jq '.hosts | length' "$fleet")"
  for ((i = 0; i < count; i++)); do
    entry="$(jq -c ".hosts[$i]" "$fleet")"
    name="$(jq -r '.name' <<< "$entry")"
    selected "$name" || continue
    if (( ! apply )); then results+=("$(host_result "$name" planned "deploy $ref, gates, rollback on a failed gate")"); continue; fi
    if [[ -n "$stopped_at" ]]; then results+=("$(host_result "$name" skipped 'the rollout stopped earlier')"); continue; fi
    set +e; info="$(remote_ops "$entry" baseline --minutes "$minutes" 2>/dev/null)"; code=$?; set -e
    if [[ "$code" == 255 || -z "$info" ]]; then results+=("$(host_result "$name" unreachable 'could not be reached')"); stopped_at="$name"; worst="$(worse "$worst" 4)"; continue; fi
    # A baseline that could not be read is not a baseline of zero: nothing is installed without one.
    baseline="$(jq -r '.baseline // empty' <<< "$info" 2>/dev/null || true)"
    if [[ "$code" != 0 || ! "$baseline" =~ ^[0-9]+$ ]]; then
      results+=("$(host_result "$name" undecided 'the throughput baseline could not be read; nothing was installed')"); stopped_at="$name"; worst="$(worse "$worst" 3)"; continue
    fi
    set +e; remote_ops "$entry" mark >/dev/null 2>&1; code=$?; set -e
    if (( code != 0 )); then results+=("$(host_result "$name" undecided 'the running release could not be recorded; nothing was installed')"); stopped_at="$name"; worst="$(worse "$worst" 3)"; continue; fi
    set +e; remote_deploy "$entry" "$ref" >/dev/null 2>&1; code=$?; set -e
    if (( code == 255 )); then results+=("$(host_result "$name" unreachable 'could not be reached')"); stopped_at="$name"; worst="$(worse "$worst" 4)"; continue; fi
    if (( code != 0 )); then
      results+=("$(host_result "$name" deploy_failed 'the release step failed: the installer restores the previous release itself, a custom deploy_command may not; look at the host')")
      stopped_at="$name"; worst="$(worse "$worst" 1)"; continue
    fi
    (( settle == 0 )) || sleep "$settle"
    set +e; gates="$(remote_ops "$entry" gates --baseline "$baseline" --tolerance "$tolerance" --minutes "$minutes" 2>/dev/null)"; code=$?; set -e
    case "$code" in
      0) results+=("$(host_result "$name" deployed 'all gates passed' "${gates:-null}")") ;;
      1)
        stopped_at="$name"
        set +e; remote_ops "$entry" rollback >/dev/null 2>&1; code=$?; set -e
        if (( code == 0 )); then results+=("$(host_result "$name" rolled_back 'a gate failed; the previous release is back' "${gates:-null}")"); worst="$(worse "$worst" 1)"
        else results+=("$(host_result "$name" rollback_failed 'a gate failed and the rollback failed: look at the host' "${gates:-null}")"); worst="$(worse "$worst" 5)"; fi ;;
      3) stopped_at="$name"; results+=("$(host_result "$name" undecided 'a gate could not be decided; nothing was rolled back' "${gates:-null}")"); worst="$(worse "$worst" 3)" ;;
      *) stopped_at="$name"; results+=("$(host_result "$name" unreachable 'the gates could not be run')"); worst="$(worse "$worst" 4)" ;;
    esac
  done
  (( ${#results[@]} )) || die_usage 'no host selected'
  emit_rollout "${results[@]}"
  return "$worst"
}

rollback() {
  local fleet="$1" count entry name out code worst=0 results=() i
  (( ${#only[@]} )) || die_usage 'rollback needs at least one --host'
  count="$(jq '.hosts | length' "$fleet")"
  for ((i = 0; i < count; i++)); do
    entry="$(jq -c ".hosts[$i]" "$fleet")"
    name="$(jq -r '.name' <<< "$entry")"
    selected "$name" || continue
    if (( ! apply )); then results+=("$(jq -nc --arg name "$name" '{name: $name, state: "planned", detail: "return to the previous release"}')"); continue; fi
    set +e; out="$(remote_ops "$entry" rollback 2>/dev/null)"; code=$?; set -e
    if [[ "$code" == 0 ]]; then results+=("$(jq -nc --arg name "$name" --argjson out "$out" '{name: $name, state: "rolled_back", detail: ("back to " + $out.to)}')")
    elif [[ "$code" == 255 ]]; then results+=("$(jq -nc --arg name "$name" '{name: $name, state: "unreachable", detail: "could not be reached"}')"); worst="$(worse "$worst" 4)"
    else results+=("$(jq -nc --arg name "$name" '{name: $name, state: "rollback_failed", detail: "look at the host"}')"); worst="$(worse "$worst" 5)"; fi
  done
  ref='' emit_rollout "${results[@]}"
  return "$worst"
}

status() {
  local fleet="$1" count entry name out code worst=0 results=() i
  count="$(jq '.hosts | length' "$fleet")"
  for ((i = 0; i < count; i++)); do
    entry="$(jq -c ".hosts[$i]" "$fleet")"
    name="$(jq -r '.name' <<< "$entry")"
    selected "$name" || continue
    set +e; out="$(remote_ops "$entry" status 2>/dev/null)"; code=$?; set -e
    if [[ "$code" == 0 ]] && jq -e . <<< "$out" >/dev/null 2>&1; then
      results+=("$(jq -nc --arg name "$name" --argjson out "$out" '{name: $name, state: "ok", detail: ("current " + ($out.current // "none") + ", previous " + ($out.previous // "none")), status: $out}')")
    else results+=("$(jq -nc --arg name "$name" '{name: $name, state: "unreachable", detail: "could not be reached"}')"); worst=4; fi
  done
  (( ${#results[@]} )) || die_usage 'no host selected'
  ref='' emit_rollout "${results[@]}"
  return "$worst"
}

main() {
  local command="${1:-}" fleet=''
  [[ -n "$command" ]] || { usage; exit 2; }
  shift
  json=0 probe=0 apply=0 only=() ref='' tolerance=50 minutes=5 settle=120
  while (( $# )); do
    case "$1" in --fleet|--host|--ref|--tolerance|--minutes|--settle) (( $# >= 2 )) || die_usage "$1 needs a value" ;; esac
    case "$1" in
      --fleet) fleet="$2"; shift 2 ;;
      --host) only+=("$2"); shift 2 ;;
      --ref) ref="$2"; shift 2 ;;
      --tolerance) tolerance="$2"; shift 2 ;;
      --minutes) minutes="$2"; shift 2 ;;
      --settle) settle="$2"; shift 2 ;;
      --apply) apply=1; shift ;;
      --probe) probe=1; shift ;;
      --json) json=1; shift ;;
      --help|-h) usage; exit 0 ;;
      *) die_usage "unknown option: $1" ;;
    esac
  done
  case "$command" in
    validate) [[ -n "$fleet" ]] || die_usage '--fleet is required'; load_fleet "$fleet"; check_selection "$fleet"; validate "$fleet" ;;
    status) [[ -n "$fleet" ]] || die_usage '--fleet is required'; load_fleet "$fleet"; check_selection "$fleet"; status "$fleet" ;;
    rollback) [[ -n "$fleet" ]] || die_usage '--fleet is required'; load_fleet "$fleet"; check_selection "$fleet"; rollback "$fleet" ;;
    deploy)
      [[ -n "$fleet" ]] || die_usage '--fleet is required'
      [[ "$ref" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]*$ ]] || die_usage '--ref is required (a branch, tag or commit; it cannot start with a dash)'
      [[ "$tolerance" =~ ^(0|[1-9][0-9]?|100)$ && "$minutes" =~ ^[1-9][0-9]*$ && "$settle" =~ ^(0|[1-9][0-9]*)$ ]] || die_usage '--tolerance (0 to 100), --minutes and --settle must be decimal numbers without a leading zero'
      load_fleet "$fleet"; check_selection "$fleet"; load_deploy_entries "$fleet"; deploy "$fleet" ;;
    *) die_usage "unknown command: $command" ;;
  esac
}
main "$@"

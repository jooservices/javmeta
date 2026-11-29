#!/usr/bin/env bash
# Operator tool for a fleet of XCrawler hosts described in a private fleet file.
#   fleet.sh validate --fleet FILE [--host NAME]... [--probe] [--json]   read-only parity of every host
# Exit codes: 0 clean, 1 differences, 2 usage or fleet file error, 3 a check could not be decided, 4 a host could not be reached.
set -Eeuo pipefail
set +x
umask 077
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
ssh_options=(-o BatchMode=yes -o ConnectTimeout=10 -o StrictHostKeyChecking=yes)

usage() { printf 'Usage: %s validate --fleet FILE [--host NAME]... [--probe] [--json]\n' "${0##*/}" >&2; }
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
  jq -e 'all(.hosts[]; (.target | test("^/[a-zA-Z0-9_./-]+$") and . != "/") and (.service_user | test("^[a-z_][a-z0-9_-]*$") and . != "root") and ((.unit_prefix // "x") | test("^[a-zA-Z0-9_-]+$")) and ((.php_binary // "/x") | test("^/[a-zA-Z0-9_./+-]+$")) and ((.embedder_port // 1 | tostring) | test("^[0-9]{1,5}$")))' "$file" >/dev/null \
    || die_usage 'a host entry has an invalid target, service_user, unit_prefix, php_binary or embedder_port'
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

main() {
  local command="${1:-}" fleet=''
  [[ -n "$command" ]] || { usage; exit 2; }
  shift
  json=0 probe=0 only=()
  while (( $# )); do
    case "$1" in --fleet|--host) (( $# >= 2 )) || die_usage "$1 needs a value" ;; esac
    case "$1" in
      --fleet) fleet="$2"; shift 2 ;;
      --host) only+=("$2"); shift 2 ;;
      --probe) probe=1; shift ;;
      --json) json=1; shift ;;
      --help|-h) usage; exit 0 ;;
      *) die_usage "unknown option: $1" ;;
    esac
  done
  case "$command" in
    validate) [[ -n "$fleet" ]] || die_usage '--fleet is required'; load_fleet "$fleet"; validate "$fleet" ;;
    *) die_usage "unknown command: $command" ;;
  esac
}
main "$@"

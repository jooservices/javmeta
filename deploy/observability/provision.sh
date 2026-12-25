#!/usr/bin/env bash
# Provision or verify OpenObserve alert rules, destinations, and dashboards from deploy/observability.
# Runtime credentials (OPENOBSERVE_*, NOTIFICATION_TELEGRAM_* / TELEGRAM_*) and database settings are loaded
# by the Laravel application; never place literal secrets in the repository.
set -euo pipefail

usage() {
  cat <<'USAGE'
Usage: deploy/observability/provision.sh [--dry-run | --verify] [--strict] [-h|--help]

  --dry-run  Print the templates, destinations, dashboards, and alerts that would be sent without contacting OpenObserve.
  --verify   Compare the live OpenObserve installation with deploy/observability and exit non-zero on any drift.
  --strict   Fail when an alert cannot be created because its metric stream has no data yet.
  -h, --help Show this help message.
USAGE
}

args=()
while [[ $# -gt 0 ]]; do
  case "$1" in
    --dry-run|--verify|--strict)
      args+=("$1")
      shift
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      printf 'Unknown option: %s\n' "$1" >&2
      usage >&2
      exit 2
      ;;
  esac
done

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
php_binary="${PHP_BINARY:-php}"
exec "$php_binary" "$root/artisan" observability:import "${args[@]}"

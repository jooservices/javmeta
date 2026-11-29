#!/usr/bin/env bash
# Writes the service account's sudoers file: only complete systemctl commands on this node's own units.
# Run as root. `--print` writes the file content to stdout and changes nothing. Idempotent.
set -Eeuo pipefail
set +x
: "${EXPORTER_UNIT:?}" "${NGINX_UNIT:?}" "${NODE_ROLE:?}" "${SERVICE_USER:?}" "${UNIT_PREFIX:?}" "${FPM_UNIT:?}"
[[ "$SERVICE_USER" =~ ^[a-z_][a-z0-9_-]*$ && "$SERVICE_USER" != root && "$UNIT_PREFIX" =~ ^[a-zA-Z0-9_-]+$ ]] || { echo 'Invalid service user or unit prefix.' >&2; exit 1; }
[[ "$NODE_ROLE" =~ ^(primary|worker)$ ]] || { echo 'NODE_ROLE must be primary or worker.' >&2; exit 1; }
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.." && pwd)"

render_sudoers() {
  local units=("$UNIT_PREFIX-horizon" "$UNIT_PREFIX-horizon-reconcile.timer" "$UNIT_PREFIX-node-sample.timer" "$UNIT_PREFIX-embedder" "$EXPORTER_UNIT")
  local unit action
  # Privilege is limited to individual manifest-selected units; the scheduler is opt-in and primary only.
  if [[ "$NODE_ROLE" == primary ]]; then units+=("$FPM_UNIT" "$NGINX_UNIT" "$UNIT_PREFIX-scheduler"); fi
  for unit in "${units[@]}"; do
    for action in stop start restart enable is-active; do
      printf '%s ALL=(root) NOPASSWD: /usr/bin/systemctl %s %s\n' "$SERVICE_USER" "$action" "$unit"
    done
  done
}

if [[ "${1:-}" == --print ]]; then render_sudoers; exit 0; fi
[[ "$EUID" == 0 ]] || { echo 'Run the sudoers installation as root.' >&2; exit 1; }
command -v jq >/dev/null || { echo 'Bootstrap jq with the OS package manager first.' >&2; exit 1; }
directory="${SUDOERS_DIR:-$(jq -er '.node.sudoers_dir' "$root/deploy/manifest.json")}"
target="$directory/$UNIT_PREFIX-units"
staged="$(mktemp "$directory/.$UNIT_PREFIX-units.XXXXXX")"
trap 'rm -f -- "$staged"' EXIT
render_sudoers > "$staged"
chmod 440 "$staged"
visudo -cf "$staged" >/dev/null
if [[ -f "$target" ]] && cmp -s "$staged" "$target"; then
  echo "Sudoers unchanged: $target"
else
  mv -f "$staged" "$target"
  echo "Sudoers installed: $target"
fi

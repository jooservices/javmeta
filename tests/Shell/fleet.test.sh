#!/usr/bin/env bash
# fleet.sh validate: every host of a private fleet file, read-only, with a table, a --json report and explicit exit codes.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/fleet-test.XXXXXX")"
trap 'chmod -R u+rwX "$fixture" 2>/dev/null || true; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/fleet.sh"
# shellcheck source=tests/Shell/lib/parity-fixture.sh
source "$root/tests/Shell/lib/parity-fixture.sh"
# ssh runs the command of the host on this machine; a host named like `down` cannot be reached.
cat > "$fixture/bin/ssh" <<'STUB'
#!/usr/bin/env bash
while [[ "$1" == -o ]]; do shift 2; done
host="$1"; command="$2"
printf '%s\n' "$host" >> "$SSH_CALLS"
[[ "$host" != *down* ]] || exit 255
exec bash -c "$command"
STUB
chmod +x "$fixture/bin/ssh"
export SSH_CALLS="$fixture/ssh-calls"

write_fleet() { # NAME:SSH:ROLE ...
  local entry hosts='[]'
  for entry in "$@"; do
    IFS=: read -r name ssh role <<< "$entry"
    hosts="$(jq --arg n "$name" --arg s "$ssh" --arg r "$role" --arg t "$node" --arg u "$user" --arg g "$group" '. + [{name:$n, ssh:$s, role:$r, target:$t, service_user:$u, unit_prefix:"xcrawler", ui_host:"ui.example.test", cc_host:"cc.example.test", gatekeeper:"192.0.2.4"}]' <<< "$hosts")"
  done
  jq -n --argjson hosts "$hosts" '{hosts: $hosts}' > "$fixture/fleet.json"
  chmod 600 "$fixture/fleet.json"
}
run() { set +e; output="$(bash "$script" "$@" 2>/dev/null)"; code=$?; set -e; }
# The service group is not part of the fleet file (the wizard makes it equal to the user), so the fixture user has to be it.
[[ "$group" == "$user" ]] || export PARITY_SKIP_GROUP_NOTE=1

build_node primary
write_fleet 'one:deploy@host-one:primary'
: > "$SSH_CALLS"
run validate --fleet "$fixture/fleet.json"
if [[ "$group" == "$user" ]]; then
  [[ "$code" == 0 ]] || { echo "$output" >&2; fail "a clean fleet has differences (exit $code)"; }
  grep -q '^one .*clean' <<< "$output" || fail 'the summary table does not show the host as clean'
fi
grep -q '== one ==' <<< "$output" || fail 'the host report is missing'
grep -q '^deploy@host-one$' "$SSH_CALLS" || fail 'the host was not contacted'

write_fleet 'one:deploy@host-one:primary' 'two:deploy@host-down:primary'
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 4 ]] || fail "an unreachable host must exit 4 (got $code)"
grep -q 'could not be reached' <<< "$output" || fail 'an unreachable host is not reported'

rm "$units/xcrawler-horizon.service"
write_fleet 'one:deploy@host-one:primary'
run validate --fleet "$fixture/fleet.json" --json
[[ "$code" == 1 ]] || fail "a difference must exit 1 (got $code)"
jq -e '.summary.differences == 1 and .hosts[0].name == "one" and ([.hosts[0].report.rows[] | select(.status == "DIFF" and .check == "unit.xcrawler-horizon.service")] | length) == 1' <<< "$output" >/dev/null || fail 'json differences are wrong'

build_node primary
write_fleet 'one:deploy@host-one:primary' 'two:deploy@host-two:primary'
: > "$SSH_CALLS"
run validate --fleet "$fixture/fleet.json" --host two
grep -qx 'deploy@host-two' "$SSH_CALLS" && ! grep -qx 'deploy@host-one' "$SSH_CALLS" || fail '--host did not limit the hosts'
run validate --fleet "$fixture/fleet.json" --host nobody
[[ "$code" == 2 ]] || fail 'a host name that is not in the fleet file must exit 2'

chmod 644 "$fixture/fleet.json"
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'a world-readable fleet file must be refused'
chmod 600 "$fixture/fleet.json"
printf '{"hosts": []}' > "$fixture/fleet.json"
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'an empty fleet must exit 2'
printf '{"hosts": [{"name":"a b","ssh":"x; rm -rf /","role":"primary","target":"/t","service_user":"u"}]}' > "$fixture/fleet.json"
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'an unsafe host entry must exit 2'
run validate
[[ "$code" == 2 ]] || fail 'a missing --fleet must exit 2'
printf '{"hosts": [{"name":"a","ssh":"deploy@a","role":"primary","target":"relative","service_user":"u"}]}' > "$fixture/fleet.json"
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'a relative target must be a usage error and not an unreachable host'
printf '{"hosts": [{"name":"a","ssh":"deploy@a","role":"primary","target":"/t","service_user":"root"}]}' > "$fixture/fleet.json"
run validate --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'root as the service user must be a usage error'
for option in --fleet --host; do
  run validate "$option"
  [[ "$code" == 2 ]] || fail "$option without a value must exit 2 (got $code)"
done
run unknown --fleet "$fixture/fleet.json"
[[ "$code" == 2 ]] || fail 'an unknown command must exit 2'
! grep -q 'never-printed-secret' <<< "$output" || fail 'a secret was printed'
echo 'OK (13 fleet scenarios)'

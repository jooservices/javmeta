#!/usr/bin/env bash
# The host side of the fleet: status, the throughput baseline, the gates of a release and the rollback of one node.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/node-ops-test.XXXXXX")"
trap 'chmod -R u+rwX "$fixture" 2>/dev/null || true; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/node-ops.sh"
# shellcheck source=tests/Shell/lib/parity-fixture.sh
source "$root/tests/Shell/lib/parity-fixture.sh"
# Stubs: php fails a named artisan command on request, psql prints a count, sudo records systemctl calls.
cat > "$fixture/bin/php" <<STUB
#!/usr/bin/env bash
for failing in \$(cat "$fixture/php-fails" 2>/dev/null); do [[ "\$*" == *"\$failing"* ]] && exit 1; done
exit 0
STUB
cat > "$fixture/bin/psql" <<STUB
#!/usr/bin/env bash
[[ ! -e "$fixture/psql-fails" ]] || exit 1
cat "$fixture/psql-count"
STUB
cat > "$fixture/bin/sudo" <<STUB
#!/usr/bin/env bash
if [[ "\$1 \$2" == '-n -u' ]]; then shift 3; exec "\$@"; fi
shift
printf '%s\n' "\$*" >> "$fixture/systemctl-calls"
STUB
chmod +x "$fixture/bin/php" "$fixture/bin/psql" "$fixture/bin/sudo"
echo 10 > "$fixture/psql-count"
base=(--target "$node" --service-user "$user")
ops() { set +e; output="$(bash "$script" "$@" 2>&1)"; code=$?; set -e; }
fresh_node() {
  build_node primary
  mkdir -p "$node/releases/r0"
  touch -d '2 days ago' "$node/releases/r0"
  rm -f "$fixture/php-fails" "$fixture/psql-fails" "$fixture/systemctl-calls"
  echo 10 > "$fixture/psql-count"
}

fresh_node
ops status "${base[@]}"
[[ "$code" == 0 ]] && jq -e '.current == "r1" and .previous == "r0" and .role == "primary"' <<< "$output" >/dev/null || fail 'status is wrong'

ops baseline "${base[@]}" --minutes 5
[[ "$code" == 0 ]] && jq -e '.baseline == 10 and .minutes == 5' <<< "$output" >/dev/null || fail 'baseline is wrong'
touch "$fixture/psql-fails"
ops baseline "${base[@]}"
[[ "$code" == 3 ]] && jq -e '.baseline == null' <<< "$output" >/dev/null || fail 'an unreadable throughput must exit 3'
rm "$fixture/psql-fails"

ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 0 ]] && jq -e '([.gates[] | select(.state != "ok")] | length) == 0 and (.gates | length) == 5' <<< "$output" >/dev/null || { echo "$output" >&2; fail 'a healthy node did not pass the gates'; }
ops gates "${base[@]}" --role worker --baseline 10 --tolerance 50
[[ "$code" == 0 ]] && jq -e '(.gates | length) == 4 and ([.gates[].gate] | index("health:startup:web") | not)' <<< "$output" >/dev/null || fail 'a worker is not checked for the web role'

echo 5 > "$fixture/psql-count"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 0 ]] || fail 'a throughput at the tolerance must pass'
echo 4 > "$fixture/psql-count"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 1 ]] && jq -e '[.gates[] | select(.gate == "throughput")][0].state == "failed"' <<< "$output" >/dev/null || fail 'a throughput below the tolerance must fail'
echo 10 > "$fixture/psql-count"
echo staging:readiness > "$fixture/php-fails"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 1 ]] && jq -e '[.gates[] | select(.gate == "staging:readiness")][0].state == "failed"' <<< "$output" >/dev/null || fail 'a failed readiness must fail the gates'
rm "$fixture/php-fails"; echo 'deploy/lib/readiness.php' > "$fixture/php-fails"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 1 ]] && jq -e '[.gates[] | select(.gate == "horizon")][0].state == "failed"' <<< "$output" >/dev/null || fail 'a Horizon that is not running must fail the gates'
rm "$fixture/php-fails"
touch "$fixture/psql-fails"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50
[[ "$code" == 3 ]] && jq -e '[.gates[] | select(.gate == "throughput")][0].state == "unknown"' <<< "$output" >/dev/null || fail 'an unreadable throughput must be undecided, not failed'
rm "$fixture/psql-fails"
ops gates "${base[@]}" --role primary --tolerance 50
[[ "$code" == 2 ]] || fail 'gates without a baseline must exit 2'

ops rollback "${base[@]}" --role primary
[[ "$code" == 0 ]] && jq -e '.rolled_back == true and .from == "r1" and .to == "r0"' <<< "$output" >/dev/null || { echo "$output" >&2; fail 'rollback failed'; }
[[ "$(basename "$(readlink -f "$node/current")")" == r0 ]] || fail 'current was not switched to the previous release'
grep -q 'restart xcrawler-horizon' "$fixture/systemctl-calls" && grep -q 'restart nginx' "$fixture/systemctl-calls" || fail 'the units were not restarted'

fresh_node; rm -rf "$node/releases/r0"
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 ]] && grep -q 'no earlier release' <<< "$output" && [[ "$(basename "$(readlink -f "$node/current")")" == r1 ]] || fail 'a rollback without an earlier release must fail and change nothing'

for bad in 'nothing' 'status --target' 'status --target relative --service-user u' 'status --target /t --service-user root' 'gates --target /t --service-user u --baseline x'; do
  set +e; bash "$script" $bad >/dev/null 2>&1; code=$?; set -e
  [[ "$code" == 2 ]] || fail "usage error '$bad' must exit 2 (got $code)"
done
echo 'OK (14 node-ops scenarios)'

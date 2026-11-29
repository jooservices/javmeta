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
# What the installer does for a release: a new directory and the current link pointing to it.
switch_to() { mkdir -p "$node/releases/$1"; ln -sfn "$node/releases/$1" "$node/current"; }
fresh_node() {
  build_node primary
  mkdir -p "$node/releases/r0"
  touch -d '2 days ago' "$node/releases/r0"
  rm -f "$fixture/php-fails" "$fixture/psql-fails" "$fixture/systemctl-calls"
  echo 10 > "$fixture/psql-count"
}

fresh_node
ops status "${base[@]}"
[[ "$code" == 0 ]] && jq -e '.current == "r1" and .previous == null and .role == "primary"' <<< "$output" >/dev/null || fail 'status is wrong (no release is recorded as the earlier one yet)'
ops mark "${base[@]}"
[[ "$code" == 0 ]] && jq -e '.marked == true and .release == "r1"' <<< "$output" >/dev/null || fail 'mark is wrong'
switch_to r2
ops status "${base[@]}"
[[ "$code" == 0 ]] && jq -e '.current == "r2" and .previous == "r1"' <<< "$output" >/dev/null || fail 'status does not show the recorded earlier release'
rm "$node/current"
ops status "${base[@]}"
jq -e '.current == null' <<< "$output" >/dev/null || fail 'an absent current must be null'
fresh_node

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

# Rollback returns to the release recorded before the deploy, never to the newest directory.
fresh_node; ops mark "${base[@]}"; switch_to r2
ops rollback "${base[@]}" --role primary
[[ "$code" == 0 ]] && jq -e '.rolled_back == true and .from == "r2" and .to == "r1"' <<< "$output" >/dev/null || { echo "$output" >&2; fail 'rollback failed'; }
[[ "$(basename "$(readlink -f "$node/current")")" == r1 ]] || fail 'current was not switched back to the recorded release'
grep -q 'restart xcrawler-horizon' "$fixture/systemctl-calls" && grep -q 'restart nginx' "$fixture/systemctl-calls" || fail 'the units were not restarted'
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 ]] && grep -q 'no recorded earlier release' <<< "$output" && [[ "$(basename "$(readlink -f "$node/current")")" == r1 ]] || fail 'a second rollback must not reactivate the failed release'

fresh_node
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 ]] && grep -q 'no recorded earlier release' <<< "$output" && [[ "$(basename "$(readlink -f "$node/current")")" == r1 ]] || fail 'a rollback without a recorded release must fail and change nothing'
ops mark "${base[@]}"; switch_to r2; rm -rf "$node/releases/r1"
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 && "$(basename "$(readlink -f "$node/current")")" == r2 ]] || fail 'a recorded release that is gone must fail the rollback'

# A target with a trailing slash still excludes the current release.
fresh_node; ops mark --target "$node/" --service-user "$user"; switch_to r2
echo "$node/releases/r2" > "$node/shared/previous-release"
ops rollback --target "$node/" --service-user "$user" --role primary
[[ "$code" == 1 ]] || fail 'the current release was accepted as the rollback target'

# A deploy that holds the lock blocks the rollback.
fresh_node; ops mark "${base[@]}"; switch_to r2
flock "$node/shared/deploy.lock" sleep 4 & locker=$!
sleep 1
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 ]] && grep -q 'holds the lock' <<< "$output" && [[ "$(basename "$(readlink -f "$node/current")")" == r2 ]] || fail 'a rollback during a deploy must be refused'
wait "$locker" || true

# The host's own unit names are restarted, and a scheduler that runs follows the release.
fresh_node; ops mark "${base[@]}"; switch_to r2
printf '#!/usr/bin/env bash\n[[ "$*" == *--quiet*-scheduler* ]] && exit 0\nexit 1\n' > "$fixture/bin/systemctl"; chmod +x "$fixture/bin/systemctl"
ops rollback "${base[@]}" --role primary --fpm-unit php8.4-fpm --nginx-unit nginx-custom --exporter-unit node-exp
[[ "$code" == 0 ]] && grep -q 'restart php8.4-fpm' "$fixture/systemctl-calls" && grep -q 'restart nginx-custom' "$fixture/systemctl-calls" && grep -q 'restart node-exp' "$fixture/systemctl-calls" || fail 'the unit names of the host were not used'
grep -q 'restart xcrawler-scheduler' "$fixture/systemctl-calls" || fail 'a running scheduler was not restarted'
fresh_node; ops mark "${base[@]}"; switch_to r2
printf '#!/usr/bin/env bash\nexit 3\n' > "$fixture/bin/systemctl"
ops rollback "${base[@]}" --role primary
[[ "$code" == 0 ]] && ! grep -q 'scheduler' "$fixture/systemctl-calls" || fail 'a scheduler that was stopped on purpose was restarted'
rm "$fixture/bin/systemctl"

# The switch must succeed before any unit restarts.
fresh_node; ops mark "${base[@]}"; switch_to r2
mkdir "$node/.rollback-$$"
printf '#!/usr/bin/env bash\nexit 1\n' > "$fixture/bin/ln"; chmod +x "$fixture/bin/ln"
ops rollback "${base[@]}" --role primary
[[ "$code" == 1 && ! -e "$fixture/systemctl-calls" ]] && grep -q 'could not be switched' <<< "$output" || fail 'a failed switch must stop before the units restart'
rm "$fixture/bin/ln"; rmdir "$node/.rollback-$$" 2>/dev/null || true

# The PHP binary of the host runs every PHP gate; the tolerance rounds up and takes decimal numbers only.
fresh_node
printf '#!/usr/bin/env bash\necho "$0 $*" >> "%s/php-custom-calls"\nexit 0\n' "$fixture" > "$fixture/bin/php-custom"; chmod +x "$fixture/bin/php-custom"
ops gates "${base[@]}" --role primary --baseline 10 --tolerance 50 --php-binary "$fixture/bin/php-custom"
[[ "$code" == 0 && "$(grep -c . "$fixture/php-custom-calls")" == 4 ]] || fail 'the PHP binary of the host did not run every PHP gate'
echo 0 > "$fixture/psql-count"
ops gates "${base[@]}" --role primary --baseline 1 --tolerance 50
[[ "$code" == 1 ]] || fail 'a throughput of 0 against a baseline of 1 must fail'
echo 1 > "$fixture/psql-count"
ops gates "${base[@]}" --role primary --baseline 1 --tolerance 50
[[ "$code" == 0 ]] || fail 'a throughput of 1 against a baseline of 1 must pass'
ops gates "${base[@]}" --role primary --baseline 1 --tolerance 08
[[ "$code" == 2 ]] || fail 'a tolerance with a leading zero must be refused'
ops gates "${base[@]}" --role primary --baseline 01 --tolerance 50
[[ "$code" == 2 ]] || fail 'a baseline with a leading zero must be refused'

for bad in 'nothing' 'status --target' 'status --target relative --service-user u' 'status --target /t --service-user root' 'gates --target /t --service-user u --baseline x'; do
  set +e; bash "$script" $bad >/dev/null 2>&1; code=$?; set -e
  [[ "$code" == 2 ]] || fail "usage error '$bad' must exit 2 (got $code)"
done
echo 'OK (26 node-ops scenarios)'

#!/usr/bin/env bash
# fleet.sh deploy: host by host, gates after each host, a failed gate rolls that host back and stops the rollout.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/fleet-deploy-test.XXXXXX")"
trap 'chmod -R u+rwX "$fixture" 2>/dev/null || true; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/fleet.sh"
# shellcheck source=tests/Shell/lib/parity-fixture.sh
source "$root/tests/Shell/lib/parity-fixture.sh"
cat > "$fixture/bin/ssh" <<'STUB'
#!/usr/bin/env bash
while [[ "$1" == -o ]]; do shift 2; done
host="$1"; command="$2"
printf '%s\n' "$host" >> "$SSH_CALLS"
[[ "$host" != *down* ]] || exit 255
exec bash -c "$command"
STUB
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
printf '#!/usr/bin/env bash\necho "$0 $*" >> "%s/php-custom-calls"\nexit 0\n' "$fixture" > "$fixture/bin/php-custom"
chmod +x "$fixture/bin/ssh" "$fixture/bin/php" "$fixture/bin/psql" "$fixture/bin/sudo" "$fixture/bin/php-custom"
export SSH_CALLS="$fixture/ssh-calls"

fresh() {
  build_node primary
  mkdir -p "$node/releases/r0"; touch -d '2 days ago' "$node/releases/r0"
  rm -f "$fixture/php-fails" "$fixture/psql-fails" "$fixture/systemctl-calls"
  echo 10 > "$fixture/psql-count"
  : > "$SSH_CALLS"
}
# The release step of the fleet file: what the installer would do, here it only records the call.
write_fleet() { # NAME:SSH ...
  local entry hosts='[]' name ssh
  for entry in "$@"; do
    IFS=: read -r name ssh <<< "$entry"
    hosts="$(jq --arg n "$name" --arg s "$ssh" --arg t "$node" --arg u "$user" --arg c "mkdir -p $node/releases/r2 && ln -sfn $node/releases/r2 $node/current && echo \"deployed \$REF\" >> $fixture/deployed" '. + [{name:$n, ssh:$s, role:"primary", target:$t, service_user:$u, unit_prefix:"xcrawler", deploy_command:$c}]' <<< "$hosts")"
  done
  jq -n --argjson hosts "$hosts" '{hosts: $hosts}' > "$fixture/fleet.json"; chmod 600 "$fixture/fleet.json"
}
run() { set +e; output="$(bash "$script" "$@" --fleet "$fixture/fleet.json" 2>/dev/null)"; code=$?; set -e; }
current() { basename "$(readlink -f "$node/current")"; }

fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'
rm -f "$fixture/deployed"
run deploy --ref v1.0.0
[[ "$code" == 0 && ! -s "$SSH_CALLS" && ! -e "$fixture/deployed" ]] || fail 'a run without --apply contacted a host or deployed'
grep -q 'one *planned' <<< "$output" && grep -q 'two *planned' <<< "$output" || fail 'the plan does not list the hosts'

run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 0 ]] || { echo "$output" >&2; fail "a healthy rollout failed (exit $code)"; }
jq -e '.stopped_at == null and ([.hosts[].state] == ["deployed", "deployed"]) and .ref == "v1.0.0"' <<< "$output" >/dev/null || fail 'the json report of a healthy rollout is wrong'
[[ "$(grep -c 'deployed v1.0.0' "$fixture/deployed")" == 2 ]] || fail 'not every host got the release'
[[ "$(grep -c 'host-one' "$SSH_CALLS")" == 4 ]] || fail 'host one must be contacted for the baseline, the mark, the release and the gates'
[[ "$(current)" == r2 ]] || fail 'a healthy rollout did not end on the new release'

# A failed gate: that host rolls back, the next host is not touched.
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'; rm -f "$fixture/deployed"
echo 'health:startup' > "$fixture/php-fails"
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 1 ]] || fail "a failed gate must exit 1 (got $code)"
jq -e '.stopped_at == "one" and .hosts[0].state == "rolled_back" and .hosts[1].state == "skipped"' <<< "$output" >/dev/null || { echo "$output" >&2; fail 'the rollout did not stop on the failed gate'; }
[[ "$(current)" == r1 ]] || fail 'the failed host was not rolled back to the release it ran before'
! grep -q 'host-two' "$SSH_CALLS" || fail 'the next host was contacted after a failed gate'
[[ "$(grep -c 'deployed v1.0.0' "$fixture/deployed")" == 1 ]] || fail 'the release reached more than one host'
jq -e '.hosts[0].gates.gates | map(select(.state == "failed")) | length >= 1' <<< "$output" >/dev/null || fail 'the report does not name the failed gate'

# A throughput below the tolerance is a failed gate too.
fresh; write_fleet 'one:deploy@host-one'
cat > "$fixture/bin/psql" <<STUB
#!/usr/bin/env bash
if [[ -e "$fixture/deployed" ]]; then echo 3; else echo 10; fi
STUB
rm -f "$fixture/deployed"
run deploy --ref v1.0.0 --apply --settle 0 --tolerance 20
[[ "$code" == 1 && "$(current)" == r1 ]] || fail 'a throughput drop of 70 percent with a 20 percent tolerance must roll the host back'

# A gate that cannot be decided stops the rollout and rolls nothing back.
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'; rm -f "$fixture/deployed"
cat > "$fixture/bin/psql" <<STUB
#!/usr/bin/env bash
if [[ -e "$fixture/deployed" ]]; then exit 1; fi
echo 10
STUB
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 3 ]] && jq -e '.hosts[0].state == "undecided" and .stopped_at == "one"' <<< "$output" >/dev/null && [[ "$(current)" == r2 ]] || fail 'an undecided gate must exit 3, stop the rollout and keep the release'

# A rollback that cannot be done is reported for a manual look.
fresh; write_fleet 'one:deploy@host-one'; rm -rf "$fixture/deployed"
# The release the host ran before is gone by the time the gate fails, so there is nothing to return to.
jq --arg c "rm -rf $node/releases/r1 && mkdir -p $node/releases/r2 && ln -sfn $node/releases/r2 $node/current" '.hosts[0].deploy_command = $c' "$fixture/fleet.json" > "$fixture/f2.json"; mv "$fixture/f2.json" "$fixture/fleet.json"; chmod 600 "$fixture/fleet.json"
echo 'health:startup' > "$fixture/php-fails"
cat > "$fixture/bin/psql" <<STUB
#!/usr/bin/env bash
echo 10
STUB
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 5 ]] && jq -e '.hosts[0].state == "rollback_failed"' <<< "$output" >/dev/null || fail 'a failed rollback must exit 5'

# An unreachable first host stops the rollout.
fresh; write_fleet 'one:deploy@host-down' 'two:deploy@host-two'
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 4 ]] && jq -e '.hosts[0].state == "unreachable" and .hosts[1].state == "skipped"' <<< "$output" >/dev/null || fail 'an unreachable host must exit 4 and stop the rollout'

# A failing release step stops the rollout before any gate.
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'
jq '.hosts[0].deploy_command = "exit 7"' "$fixture/fleet.json" > "$fixture/f2.json"; mv "$fixture/f2.json" "$fixture/fleet.json"; chmod 600 "$fixture/fleet.json"
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 1 ]] && jq -e '.hosts[0].state == "deploy_failed" and .hosts[1].state == "skipped"' <<< "$output" >/dev/null || fail 'a failed release step must exit 1 and stop the rollout'


# A baseline that cannot be read stops the host before anything is installed.
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'; rm -f "$fixture/deployed"
touch "$fixture/psql-fails"
cat > "$fixture/bin/psql" <<STUB
#!/usr/bin/env bash
[[ ! -e "$fixture/psql-fails" ]] || exit 1
echo 10
STUB
run deploy --ref v1.0.0 --apply --settle 0 --json
[[ "$code" == 3 && ! -e "$fixture/deployed" && "$(current)" == r1 ]] && jq -e '.hosts[0].state == "undecided" and .hosts[1].state == "skipped"' <<< "$output" >/dev/null || fail 'an unreadable baseline must stop the host before the release step'
rm -f "$fixture/psql-fails"

# The most urgent exit code survives later hosts: a failed rollback (5) is not replaced by an unreachable host (4).
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-down'
run rollback --host one --host two --apply --json
[[ "$code" == 5 ]] && jq -e '.hosts[0].state == "rollback_failed" and .hosts[1].state == "unreachable"' <<< "$output" >/dev/null || fail 'an unreachable host replaced the failed rollback exit code'

# The release step clones a branch, a tag or a full commit, and the host brings its own PHP binary and unit names.
repo="$fixture/repo"; git init -q -b main "$repo"; git -C "$repo" config user.name t; git -C "$repo" config user.email t@example.test
mkdir -p "$repo/deploy"; printf '#!/usr/bin/env bash\necho "$*" >> "%s/installer-calls"\n' "$fixture" > "$repo/deploy/install.sh"
git -C "$repo" add . ; git -C "$repo" -c core.hooksPath=/dev/null commit -qm 'test: Installer'; git -C "$repo" tag v9.9.9
sha="$(git -C "$repo" rev-parse HEAD)"
fresh; write_fleet 'one:deploy@host-one'
jq --arg r "$repo" --arg a "$fixture/answers.json" --arg php "$fixture/bin/php-custom" 'del(.hosts[0].deploy_command) | .hosts[0] += {repo_url:$r, answers:$a, install_flags:["--skip-os-install"], php_binary:$php, fpm_unit:"php8.4-fpm"}' "$fixture/fleet.json" > "$fixture/f2.json"; mv "$fixture/f2.json" "$fixture/fleet.json"; chmod 600 "$fixture/fleet.json"
: > "$fixture/php-custom-calls"
for ref in main v9.9.9 "$sha"; do
  rm -f "$fixture/installer-calls"
  run deploy --ref "$ref" --apply --settle 0
  [[ -s "$fixture/installer-calls" ]] && grep -q -- "--ref $ref --apply --skip-os-install" "$fixture/installer-calls" || fail "the release step did not run for the ref $ref"
done
grep -q 'artisan staging:readiness' "$fixture/php-custom-calls" || fail 'the PHP binary of the host was not used for the gates'

# rollback: a plan without --apply, the previous release with it, and always named hosts.
fresh; write_fleet 'one:deploy@host-one' 'two:deploy@host-two'
bash "$root/deploy/node-ops.sh" mark --target "$node" --service-user "$user" >/dev/null; ln -sfn "$node/releases/r0" "$node/current"
run rollback --host one
[[ "$code" == 0 && ! -s "$SSH_CALLS" && "$(current)" == r0 ]] || fail 'rollback without --apply changed or contacted something'
run rollback --host one --apply --json
[[ "$code" == 0 && "$(current)" == r1 ]] && jq -e '.hosts[0].state == "rolled_back"' <<< "$output" >/dev/null || fail 'rollback --apply did not return to the previous release'
run rollback
[[ "$code" == 2 ]] || fail 'rollback without a host must exit 2'

# status.
fresh; write_fleet 'one:deploy@host-one'
bash "$root/deploy/node-ops.sh" mark --target "$node" --service-user "$user" >/dev/null; ln -sfn "$node/releases/r0" "$node/current"
run status --json
[[ "$code" == 0 ]] && jq -e '.hosts[0].status.current == "r0" and .hosts[0].status.previous == "r1"' <<< "$output" >/dev/null || fail 'status is wrong'
run status
grep -q 'current r0, previous r1' <<< "$output" || fail 'the status table is wrong'

# usage.
run deploy
[[ "$code" == 2 ]] || fail 'deploy without --ref must exit 2'
run deploy --ref '-bad'
[[ "$code" == 2 ]] || fail 'a ref that starts with a dash must exit 2'
jq 'del(.hosts[0].deploy_command)' "$fixture/fleet.json" > "$fixture/f2.json"; mv "$fixture/f2.json" "$fixture/fleet.json"; chmod 600 "$fixture/fleet.json"
run deploy --ref v1
[[ "$code" == 2 ]] || fail 'a host without a release source must exit 2'
run deploy --ref v1 --host nobody
[[ "$code" == 2 ]] || fail 'an unknown host must exit 2'
echo 'OK (17 fleet deploy scenarios)'

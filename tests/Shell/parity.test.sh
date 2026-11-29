#!/usr/bin/env bash
# Parity validation is read-only: a node built like the wizard builds it is clean, and each difference is reported.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/parity-test.XXXXXX")"
trap 'chmod -R u+rwX "$fixture" 2>/dev/null || true; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/parity.sh"
# shellcheck source=tests/Shell/lib/parity-fixture.sh
source "$root/tests/Shell/lib/parity-fixture.sh"
run() { set +e; output="$(bash "$script" "$@" "${args[@]}" 2>&1)"; code=$?; set -e; }

build_node primary
run --role primary
[[ "$code" == 0 ]] || { echo "$output" >&2; fail "a node built like the wizard builds it has differences (exit $code)"; }
grep -q 'SKIP' <<< "$output" || fail 'unprobed checks are not reported as skipped'
! grep -q 'never-printed-secret' <<< "$output" || fail 'a secret was printed'

build_node worker
run --role worker
[[ "$code" == 0 ]] || { echo "$output" >&2; fail "a clean worker has differences (exit $code)"; }

build_node primary
rm "$units/xcrawler-horizon.service"
run --role primary
[[ "$code" == 1 ]] && grep -q 'unit.xcrawler-horizon.service.*DIFF' <<< "$output" || fail 'a missing unit is not reported'

build_node primary; echo 'extra' >> "$sudoers/xcrawler-units"
run --role primary
[[ "$code" == 1 ]] && grep -Eq '^sudoers .*DIFF' <<< "$output" || fail 'a changed sudoers is not reported'

build_node primary; chmod 600 "$node/shared/.env"
run --role primary
[[ "$code" == 1 ]] && grep -q 'release.env-mode.*600.*DIFF' <<< "$output" || fail 'a wrong env mode is not reported'

build_node primary; sed -i '/^APP_KEY=/d' "$node/shared/.env"
run --role primary
[[ "$code" == 1 ]] && grep -q 'missing: .*APP_KEY' <<< "$output" || fail 'a missing env key is not reported'

build_node primary; rm "$node/current"
run --role primary
[[ "$code" == 1 ]] && grep -q 'release.current.*missing.*DIFF' <<< "$output" || fail 'a missing release link is not reported'

build_node worker; rm -r "$units/xcrawler-scheduler.service.d"
run --role worker
[[ "$code" == 1 ]] && grep -q 'scheduler.worker-dropin.*missing.*DIFF' <<< "$output" || fail 'a missing scheduler drop-in is not reported'

build_node primary; sed -i '/^ELASTICSEARCH_HOST=/d;/^ELASTICSEARCH_VERIFY_SSL=/d' "$node/shared/.env"; printf 'ELASTICSEARCH_HOST=https://es.example.test:9200\nELASTICSEARCH_VERIFY_SSL=true\n' >> "$node/shared/.env"
run --role primary
[[ "$code" == 1 ]] && grep -q 'es.ca-trust.*missing.*DIFF' <<< "$output" || fail 'a missing CA is not reported'
touch "$ca/xcrawler.crt"
run --role primary
[[ "$code" == 0 ]] || fail 'an installed CA is reported as a difference'

build_node primary; chmod 000 "$node/shared/.env"
run --role primary
[[ "$code" == 1 ]] && grep -q 'env not readable.*UNKNOWN' <<< "$output" || fail 'an unreadable env is not reported as undecided'
chmod 640 "$node/shared/.env"
# A check that cannot be decided exits 3 when nothing differs.
set +e; output="$(bash "$script" --role primary --target "$node" --service-user "$user" --service-group "$group" --ui-host ui.example.test --cc-host cc.example.test 2>&1)"; code=$?; set -e
[[ "$code" == 3 ]] && grep -q 'needs --ui-host, --cc-host and --gatekeeper.*UNKNOWN' <<< "$output" || fail 'an undecidable check must exit 3'

build_node primary
run --role primary --json
[[ "$code" == 0 ]] && jq -e '.summary.differences == 0 and (.rows | length) > 10 and .role == "primary"' <<< "$output" >/dev/null || fail 'json report is wrong'
! grep -q 'never-printed-secret' <<< "$output" || fail 'the json report printed a secret'
rm "$units/xcrawler-horizon.service"
run --role primary --json
[[ "$code" == 1 ]] && jq -e '.summary.differences >= 1 and ([.rows[] | select(.status == "DIFF")] | length) >= 1' <<< "$output" >/dev/null || fail 'json differences are wrong'

if bash "$script" --service-user "$user" --role primary 2>/dev/null; then fail 'missing target accepted'; fi
bash "$script" --service-user "$user" --role primary >/dev/null 2>&1 || [[ $? == 2 ]] || fail 'usage error must exit 2'
bash "$script" --target "$node" --service-user root --role primary >/dev/null 2>&1 || [[ $? == 2 ]] || fail 'root service user must exit 2'
echo 'OK (15 parity scenarios)'

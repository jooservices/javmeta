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

# The enabled nginx link must lead to the site of this node, not to any other file.
build_node primary; rm "$enabled/xcrawler"; ln -s /dev/null "$enabled/xcrawler"
run --role primary
[[ "$code" == 1 ]] && grep -q 'site.nginx-enabled.*links elsewhere.*DIFF' <<< "$output" || fail 'a link to another file is accepted as the enabled site'

# The values the units were rendered from come from flags: a node with its own PHP binary is clean, not a difference.
build_node primary
export PHP_BINARY=/opt/php8.5/bin/php
sync_node_units "$root/deploy/production/node" "$units" primary xcrawler apply 0 >/dev/null
set +e; output="$(env -u PHP_BINARY bash "$script" --role primary "${args[@]}" 2>&1)"; code=$?; set -e
[[ "$code" == 1 ]] && grep -q 'unit.xcrawler-horizon.service.*DIFF' <<< "$output" || fail 'a custom PHP binary without its flag must differ from the default'
set +e; output="$(env -u PHP_BINARY bash "$script" --role primary --php-binary /opt/php8.5/bin/php "${args[@]}" 2>&1)"; code=$?; set -e
[[ "$code" == 0 ]] || { echo "$output" >&2; fail 'a custom PHP binary given by flag is a difference'; }
set +e; output="$(bash "$script" --role primary "${args[@]}" 2>&1)"; code=$?; set -e
[[ "$code" == 0 ]] || fail 'an inherited PHP_BINARY was replaced by the manifest default'
export PHP_BINARY=/usr/bin/php8.5

# A password with $, " and \ is sent to the database exactly as the wizard received it.
build_node primary
sed -i '/^DB_PASSWORD=/d' "$node/shared/.env"
printf 'DB_PASSWORD="a\\$b\\"c\\\\d"\n' >> "$node/shared/.env"
printf '#!/usr/bin/env bash\nprintf "%%s" "$PGPASSWORD" > "%s/pgpassword"\necho UTC\n' "$fixture" > "$fixture/bin/psql"
printf '#!/usr/bin/env bash\necho value\n' > "$fixture/bin/redis-cli"
chmod +x "$fixture/bin/psql" "$fixture/bin/redis-cli"
run --role primary --probe
[[ "$code" == 0 ]] || { echo "$output" >&2; fail 'the probes of a clean node failed'; }
[[ "$(cat "$fixture/pgpassword")" == 'a$b"c\d' ]] || fail "the database password was not decoded: $(cat "$fixture/pgpassword")"
grep -q 'db.timezone *UTC *UTC *OK' <<< "$output" || fail 'the database timezone is not reported'
! grep -q 'a.b.c.d' <<< "$output" || fail 'the password was printed'
rm "$fixture/bin/psql" "$fixture/bin/redis-cli"

if bash "$script" --service-user "$user" --role primary 2>/dev/null; then fail 'missing target accepted'; fi
bash "$script" --service-user "$user" --role primary >/dev/null 2>&1 || [[ $? == 2 ]] || fail 'usage error must exit 2'
bash "$script" --target "$node" --service-user root --role primary >/dev/null 2>&1 || [[ $? == 2 ]] || fail 'root service user must exit 2'
for option in --target --service-user --role --unit-prefix --php-binary; do
  set +e; bash "$script" "$option" >/dev/null 2>&1; code=$?; set -e
  [[ "$code" == 2 ]] || fail "$option without a value must exit 2 (got $code)"
done
echo 'OK (20 parity scenarios)'

#!/usr/bin/env bash
# The vmtools role installs the browser host in a disposable namespace, twice, and the second run changes nothing.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/vmtools-test.XXXXXX")"
trap 'chmod -R u+rwX "$fixture" 2>/dev/null || true; rm -rf -- "$fixture"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
script="$root/deploy/vmtools.sh"
ns="$fixture/ns"
mkdir -p "$fixture/bin" "$fixture/crawlerx/scripts" "$fixture/release/flaresolverr/_internal"

# A CrawlerX package with the scripts the role copies, and a FlareSolverr release archive served from a file.
for f in $(jq -r '.fetch_scripts[]' "$root/deploy/vmtools/vmtools.json"); do echo "// $f" > "$fixture/crawlerx/scripts/$f"; done
echo '{"name":"crawlerx-scripts","dependencies":{"playwright":"1.65.1"}}' > "$fixture/crawlerx/package.json"
echo '{"lockfileVersion":3}' > "$fixture/crawlerx/package-lock.json"
printf '#!/usr/bin/env bash\necho flaresolverr\n' > "$fixture/release/flaresolverr/flaresolverr"; chmod +x "$fixture/release/flaresolverr/flaresolverr"
tar -czf "$fixture/flaresolverr.tar.gz" -C "$fixture/release" flaresolverr
export VMTOOLS_FLARESOLVERR_URL="file://$fixture/flaresolverr.tar.gz" VMTOOLS_FLARESOLVERR_SHA256="$(sha256sum "$fixture/flaresolverr.tar.gz" | cut -d' ' -f1)"
export CALLS="$fixture/calls"
cat > "$fixture/bin/stub" <<'STUB'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >> "$CALLS"
if [[ "${0##*/}" == npm && "$1" == ci ]]; then mkdir -p node_modules; fi
exit 0
STUB
chmod +x "$fixture/bin/stub"
for tool in npm npx; do ln -s stub "$fixture/bin/$tool"; done
export PATH="$fixture/bin:$PATH"
run() { set +e; output="$(bash "$script" "$@" --crawlerx "$fixture/crawlerx" --prefix "$ns" 2>&1)"; code=$?; set -e; }

# Dry run: a plan, nothing written, nothing executed.
run
[[ "$code" == 0 ]] || { echo "$output" >&2; fail 'dry run failed'; }
grep -q 'WOULD: install FlareSolverr' <<< "$output" || fail 'dry run did not plan FlareSolverr'
[[ ! -e "$ns" && ! -e "$CALLS" ]] || fail 'dry run changed state or ran a command'

# First apply installs everything.
run --apply
[[ "$code" == 0 ]] || { echo "$output" >&2; fail "apply failed (exit $code)"; }
home="$ns/home/joos"
[[ -x "$home/flaresolverr/flaresolverr/flaresolverr" && "$(cat "$home/flaresolverr/VERSION")" == v3.5.2 ]] || fail 'FlareSolverr not installed'
for f in $(jq -r '.fetch_scripts[]' "$root/deploy/vmtools/vmtools.json"); do [[ -f "$home/crawlerx-fetch/scripts/$f" ]] || fail "fetch script $f missing"; done
grep -q '^npm ci --omit=dev' "$CALLS" && grep -q '^npx --no-install playwright install chromium' "$CALLS" || fail 'dependencies and Chromium were not installed'
[[ -x "$ns/usr/local/bin/xcrawler-browser-watchdog" && -x "$ns/usr/local/bin/xcrawler-egress-probe" ]] || fail 'scripts not installed'
[[ -d "$ns/var/lib/prometheus/node-exporter" ]] || fail 'textfile directory missing'
for unit in $(jq -r '.units[]' "$root/deploy/vmtools/vmtools.json"); do
  [[ -f "$ns/etc/systemd/system/$unit" ]] || fail "unit $unit missing"
  ! grep -q '@[A-Z_]*@' "$ns/etc/systemd/system/$unit" || fail "unit $unit has an unresolved placeholder"
done
grep -q "^WorkingDirectory=/home/joos/crawlerx-fetch$" "$ns/etc/systemd/system/playwright.service" || fail 'fetch directory not rendered'
grep -q '^Environment=CRAWLERX_BROWSER_MAX_CONCURRENCY=8$' "$ns/etc/systemd/system/playwright.service" || fail 'concurrency not rendered'
grep -q '^User=joos$' "$ns/etc/systemd/system/flaresolverr.service" || fail 'service account not rendered'
grep -q '^Alias=crawlerx-fetch.service$' "$ns/etc/systemd/system/playwright.service" || fail 'the legacy unit alias is missing'
grep -q '^Environment=BROWSER_USER=joos$' "$ns/etc/systemd/system/xcrawler-clean-browser-tmp.service" || fail 'watchdog account not rendered'
grep -q 'UNIT: daemon-reload' <<< "$output" || fail 'units were not reloaded'
for unit in flaresolverr.service playwright.service xcrawler-clean-browser-tmp.timer xcrawler-egress-probe.timer; do grep -q "UNIT: enable --now $unit" <<< "$output" || fail "$unit was not enabled"; done

# Second apply: nothing changes, nothing restarts, nothing is installed again.
: > "$CALLS"
run --apply
[[ "$code" == 0 ]] || { echo "$output" >&2; fail 'second apply failed'; }
grep -q 'Summary: applied, changed=0 ' <<< "$output" || { echo "$output" >&2; fail 'the second apply changed something'; }
! grep -q 'UNIT:' <<< "$output" || fail 'the second apply touched systemd'
[[ ! -s "$CALLS" ]] || fail 'the second apply ran a command'

# A changed script is replaced alone, and its units are not reloaded.
echo '// changed' >> "$fixture/crawlerx/scripts/fetch-server.mjs"
run --apply
grep -q 'CHANGED: fetch server script fetch-server.mjs' <<< "$output" && grep -q 'UNIT: restart playwright.service' <<< "$output" || fail 'a new fetch script did not restart the Playwright service'
! grep -q 'daemon-reload' <<< "$output" || fail 'a script change reloaded systemd'

# --json, another account and the failure paths.

run --apply --json
jq -e '.apply == true and .changed == 0 and (.steps | length) > 10' <<< "$output" >/dev/null || fail 'json report is wrong'
# The installed scripts run: the watchdog reports without killing in a dry run, the probe writes its textfile metrics.
printf '#!/usr/bin/env bash\necho 203.0.113.5\n' > "$fixture/bin/curl"; chmod +x "$fixture/bin/curl"
run --apply
set +e; report="$(DRY=1 BROWSER_USER="$(id -un)" TEXTFILE_DIR="$ns/var/lib/prometheus/node-exporter" bash "$ns/usr/local/bin/xcrawler-browser-watchdog" 2>&1)"; code=$?; set -e
[[ "$code" == 0 ]] && grep -q 'would-reap' <<< "$report" || { echo "$report" >&2; fail 'the watchdog dry run failed'; }
[[ ! -e "$ns/var/lib/prometheus/node-exporter/xcrawler_browser.prom" ]] || fail 'a dry run wrote metrics'
TEXTFILE_DIR="$ns/var/lib/prometheus/node-exporter" STATE_FILE="$ns/var/lib/xcrawler-egress/state" bash "$ns/usr/local/bin/xcrawler-egress-probe"
grep -q 'xcrawler_egress_info{ip="203.0.113.5"' "$ns/var/lib/prometheus/node-exporter/xcrawler_egress.prom" || fail 'the egress probe wrote no metrics'
grep -q '^xcrawler_egress_probe_ok 1$' "$ns/var/lib/prometheus/node-exporter/xcrawler_egress.prom" || fail 'the egress probe is not ok'
rm "$fixture/bin/curl"
rm -rf "$ns"
run --apply --user svc
grep -q '^User=svc$' "$ns/etc/systemd/system/flaresolverr.service" && [[ -d "$ns/home/svc/crawlerx-fetch" ]] || fail 'another account was not honoured'
rm -rf "$ns"
VMTOOLS_FLARESOLVERR_SHA256=0000000000000000000000000000000000000000000000000000000000000000 run --apply
[[ "$code" == 1 ]] && grep -q 'does not match its checksum' <<< "$output" && [[ ! -e "$ns/home/joos/flaresolverr/VERSION" ]] || fail 'a bad checksum was accepted'
rm -rf "$ns"
rm "$fixture/crawlerx/package-lock.json"
run --apply
[[ "$code" == 1 ]] && grep -q 'package-lock.json is missing' <<< "$output" || fail 'a missing lock file was accepted'
if bash "$script" --apply --prefix "$ns" > /dev/null 2>&1; then fail 'a missing --crawlerx was accepted'; fi
if bash "$script" --crawlerx "$fixture/crawlerx" --user root --prefix "$ns" >/dev/null 2>&1; then fail 'root accepted as the browser account'; fi
echo 'OK (10 vmtools scenarios)'

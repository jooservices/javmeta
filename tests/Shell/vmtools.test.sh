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
# The whole import closure of the entry point, as the CrawlerX package ships it.
for f in fetch-server playwright-fetch puppeteer-stealth-fetch ssrf-guard ssrf-proxy fetch-limits request-security interstitials robots-fetch robots-policy; do echo "// $f" > "$fixture/crawlerx/scripts/$f.mjs"; done
echo '{"name":"crawlerx-scripts","dependencies":{"playwright":"1.65.1"}}' > "$fixture/crawlerx/package.json"
echo '{"lockfileVersion":3}' > "$fixture/crawlerx/package-lock.json"
printf '#!/usr/bin/env bash\necho flaresolverr\n' > "$fixture/release/flaresolverr/flaresolverr"; chmod +x "$fixture/release/flaresolverr/flaresolverr"
tar -czf "$fixture/flaresolverr.tar.gz" -C "$fixture/release" flaresolverr
export VMTOOLS_FLARESOLVERR_URL="file://$fixture/flaresolverr.tar.gz" VMTOOLS_FLARESOLVERR_SHA256="$(sha256sum "$fixture/flaresolverr.tar.gz" | cut -d' ' -f1)"
export CALLS="$fixture/calls"
cat > "$fixture/bin/stub" <<'STUB'
#!/usr/bin/env bash
printf '%s %s\n' "${0##*/}" "$*" >> "$CALLS"
if [[ "${0##*/}" == npm && "$1" == ci ]]; then mkdir -p node_modules; echo 'npm noise on stdout'; fi
if [[ "${0##*/}" == npx && -e "$CALLS.fail-chromium" ]]; then rm -f "$CALLS.fail-chromium"; exit 1; fi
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
for f in $(cd "$fixture/crawlerx/scripts" && ls -1 -- *.mjs); do [[ -f "$home/crawlerx-fetch/scripts/$f" ]] || fail "fetch script $f missing"; done
[[ -f "$home/crawlerx-fetch/scripts/robots-policy.mjs" && -f "$home/crawlerx-fetch/scripts/fetch-limits.mjs" ]] || fail 'the modules the entry point imports were not installed'
[[ -f "$home/crawlerx-fetch/.dependencies-installed" ]] || fail 'the dependency marker was not written'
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

# The output of the tools never reaches the json report (stdout only: the unit lines go to stderr).
echo '{"lockfileVersion":3}' > "$fixture/crawlerx/package-lock.json"
rm -rf "$ns"
set +e; output="$(bash "$script" --apply --json --crawlerx "$fixture/crawlerx" --prefix "$ns" 2>/dev/null)"; code=$?; set -e
jq -e '.apply == true and .changed > 10' <<< "$output" >/dev/null || { echo "$output" >&2; fail 'tool output polluted the json report'; }

# A failed Chromium install is retried, not remembered as done.
rm -rf "$ns"; : > "$CALLS"; touch "$CALLS.fail-chromium"
run --apply
[[ "$code" == 1 ]] && grep -q 'playwright install chromium failed' <<< "$output" && [[ ! -e "$ns/home/joos/crawlerx-fetch/.dependencies-installed" ]] || fail 'a failed Chromium install was accepted'
: > "$CALLS"
run --apply
[[ "$code" == 0 ]] && grep -q '^npx --no-install playwright install chromium' "$CALLS" && [[ -e "$ns/home/joos/crawlerx-fetch/.dependencies-installed" ]] || fail 'the retry did not install Chromium'

# A changed unit restarts its service, an identical run does not.
run --apply --max-concurrency 2
grep -q 'UNIT: restart playwright.service' <<< "$output" && grep -q '^Environment=CRAWLERX_BROWSER_MAX_CONCURRENCY=2$' "$ns/etc/systemd/system/playwright.service" || fail 'a new concurrency did not restart the Playwright service'
run --apply --max-concurrency 2
! grep -q 'UNIT:' <<< "$output" || fail 'an identical run restarted a service'

# A restart that is due survives a failed run.
rm -rf "$ns"; run --apply
echo old > "$ns/home/joos/flaresolverr/VERSION"
mv "$fixture/crawlerx/package-lock.json" "$fixture/lock.keep"
run --apply
[[ "$code" == 1 ]] || fail 'a missing lock file must fail the run'
mv "$fixture/lock.keep" "$fixture/crawlerx/package-lock.json"
run --apply
grep -q 'UNIT: restart flaresolverr.service' <<< "$output" || fail 'the restart of the upgraded FlareSolverr was lost after a failed run'
run --apply
! grep -q 'UNIT:' <<< "$output" || fail 'the restart was repeated'

# A hand-built crawlerx-fetch.service is retired before the alias is enabled.
rm -rf "$ns"; mkdir -p "$ns/etc/systemd/system/crawlerx-fetch.service.d"
printf '[Service]\nExecStart=/usr/local/bin/node scripts/fetch-server.mjs\n' > "$ns/etc/systemd/system/crawlerx-fetch.service"
run --apply
[[ "$code" == 0 ]] && grep -q 'CHANGED: retire the hand-built crawlerx-fetch.service' <<< "$output" || { echo "$output" >&2; fail 'the hand-built unit was not retired'; }
ls "$ns"/etc/systemd/system/ | grep -q '^crawlerx-fetch.service.retired-' && [[ ! -e "$ns/etc/systemd/system/crawlerx-fetch.service" ]] || fail 'the hand-built unit was not kept aside'
[[ "$(grep -n 'retire' <<< "$output" | head -1 | cut -d: -f1)" -lt "$(grep -n 'UNIT: enable --now playwright.service' <<< "$output" | head -1 | cut -d: -f1)" ]] || fail 'the legacy unit must be retired before playwright.service is enabled'

# A helper that cannot be installed fails the run.
rm -rf "$ns"
printf '#!/usr/bin/env bash\n[[ "$*" != *xcrawler-egress-probe* ]] || exit 1\nexec /usr/bin/install "$@"\n' > "$fixture/bin/install"; chmod +x "$fixture/bin/install"
run --apply
[[ "$code" == 1 ]] && grep -q 'failed: script xcrawler-egress-probe' <<< "$output" || fail 'a failed install was reported as done'
rm "$fixture/bin/install"

# The shared embedding service: installed only on request, with its own account's unit, code and virtual environment.
rm -rf "$ns"
run --apply
[[ ! -e "$ns/etc/systemd/system/embedder.service" && ! -e "$ns/opt/embedder" ]] || fail 'the embedder was installed without --with-embedder'
cat > "$fixture/bin/python3" <<STUB
#!/usr/bin/env bash
printf '%s %s\n' "python3" "\$*" >> "\$CALLS"
if [[ "\$1 \$2" == '-m venv' ]]; then
  mkdir -p "\$3/bin"
  printf '#!/usr/bin/env bash\nexit 0\n' > "\$3/bin/python"
  printf '#!/usr/bin/env bash\nprintf "pip %%s\\\\n" "\$*" >> "%s"\nexit 0\n' "\$CALLS" > "\$3/bin/pip"
  chmod +x "\$3/bin/python" "\$3/bin/pip"
fi
exit 0
STUB
chmod +x "$fixture/bin/python3"
: > "$CALLS"
run --apply --with-embedder
[[ "$code" == 0 ]] || { echo "$output" >&2; fail 'the embedder install failed'; }
[[ -f "$ns/opt/embedder/app/embedder_service/app.py" && -f "$ns/opt/embedder/app/embedder_service/registry.py" ]] || fail 'the embedder code was not installed'
[[ -x "$ns/opt/embedder/venv/bin/python" && -f "$ns/opt/embedder/.dependencies-installed" ]] || fail 'the embedder virtual environment was not built'
grep -q '^pip install --no-cache-dir --index-url https://download.pytorch.org/whl/cpu torch==2.15.0+cpu' "$CALLS" && grep -q '^pip install --no-cache-dir -r .*requirements.production.txt' "$CALLS" || fail 'PyTorch and the requirements were not installed'
unit="$ns/etc/systemd/system/embedder.service"
for line in 'User=embedder' 'CPUQuota=600%' 'MemoryMax=10G' 'Nice=10' 'TasksMax=256' 'NoNewPrivileges=true' 'ProtectSystem=strict' 'ProtectHome=true' 'PrivateTmp=true' 'PrivateDevices=true' 'CapabilityBoundingSet=' 'Restart=on-failure' 'RestartSec=2' 'RestartMaxDelaySec=60' 'StateDirectory=embedder' 'Environment=EMBEDDER_PORT=8000' 'Environment=HF_HOME=/var/lib/embedder/hf'; do
  grep -qx -- "$line" "$unit" || fail "the embedder unit lacks $line"
done
grep -q 'UNIT: enable --now embedder.service' <<< "$output" || fail 'the embedder unit was not enabled'

# Nothing changes on a second run, and new code restarts only the embedder.
: > "$CALLS"
run --apply --with-embedder
grep -q 'changed=0 ' <<< "$output" && ! grep -q 'UNIT:' <<< "$output" && [[ ! -s "$CALLS" ]] || fail 'the second embedder run changed something'
cp "$root/embedder/embedder_service/__init__.py" "$fixture/init.bak"
echo '# changed' >> "$root/embedder/embedder_service/__init__.py"
run --apply --with-embedder
cp "$fixture/init.bak" "$root/embedder/embedder_service/__init__.py"
grep -q 'CHANGED: embedder module __init__.py' <<< "$output" && grep -q 'UNIT: restart embedder.service' <<< "$output" && ! grep -q 'restart playwright' <<< "$output" || fail 'new embedder code did not restart the embedder alone'
# A virtual environment whose pip bootstrap failed (a python, no pip) is made again; a complete one is left alone.
rm -f "$ns/opt/embedder/venv/bin/pip"
: > "$CALLS"
run --apply --with-embedder
grep -q '^python3 -m venv' "$CALLS" && [[ -x "$ns/opt/embedder/venv/bin/pip" ]] && grep -q 'CHANGED: embedder virtual environment' <<< "$output" || fail 'an environment without pip was not repaired'
rm "$fixture/bin/python3"
echo 'OK (22 vmtools scenarios)'

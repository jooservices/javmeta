#!/usr/bin/env bash
# End-to-end test for deploy/observability/provision.sh against a local fake OpenObserve HTTP API.
set -euo pipefail

root="$(cd -- "$(dirname -- "$0")/../.." && pwd -P)"
mkdir -p "$root/.tmp"
fixture="$(mktemp -d "$root/.tmp/observability-provision-test.XXXXXX")"
server_pid=""

cleanup() {
  if [[ -n "$server_pid" ]]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  rm -rf -- "$fixture"
}
trap cleanup EXIT INT TERM

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

cat > "$fixture/fake_openobserve.py" <<'PY'
import base64
import json
import sys
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs, unquote, urlparse

ready_path = sys.argv[1]
expected_auth = "Basic " + base64.b64encode(b"fake-oo@local.test:fake-oo-pass").decode("ascii")

state = {
    "templates": {},
    "destinations": {},
    "dashboards": {},
    "alerts": {},
    "requests": [],
    "next_id": 1,
}


def next_id(prefix):
    value = f"{prefix}-{state['next_id']}"
    state["next_id"] += 1
    return value


class Handler(BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        return

    def send_json(self, status, payload):
        body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def read_json(self):
        length = int(self.headers.get("Content-Length", "0"))
        if length <= 0:
            return {}
        return json.loads(self.rfile.read(length).decode("utf-8"))

    def require_auth(self):
        if self.headers.get("Authorization") != expected_auth:
            self.send_json(401, {"message": "unauthorized"})
            return False
        return True

    def record(self, method, path):
        state["requests"].append({"method": method, "path": path})

    def do_GET(self):
        parsed = urlparse(self.path)
        path = parsed.path
        if path == "/_test/stats":
            counts = {}
            for req in state["requests"]:
                key = f"{req['method']} {req['path']}"
                counts[key] = counts.get(key, 0) + 1
            self.send_json(200, {
                "total_requests": len(state["requests"]),
                "writes": sum(1 for r in state["requests"] if r["method"] in ("POST", "PUT")),
                "templates": len(state["templates"]),
                "destinations": len(state["destinations"]),
                "dashboards": len(state["dashboards"]),
                "alerts": len(state["alerts"]),
                "counts": counts,
            })
            return

        if not self.require_auth():
            return
        self.record("GET", path)

        if path == "/api/default/alerts/templates":
            self.send_json(200, list(state["templates"].values()))
            return
        if path == "/api/default/alerts/destinations":
            self.send_json(200, list(state["destinations"].values()))
            return
        if path == "/api/default/dashboards":
            summaries = [
                {
                    "dashboard_id": item["dashboard_id"],
                    "title": item["body"]["title"],
                    "hash": item["hash"],
                    "folder_id": item["folder_id"],
                }
                for item in state["dashboards"].values()
            ]
            self.send_json(200, {"dashboards": summaries})
            return
        if path.startswith("/api/default/dashboards/"):
            dashboard_id = unquote(path[len("/api/default/dashboards/"):])
            item = state["dashboards"].get(dashboard_id)
            if item is None:
                self.send_json(404, {"message": "not found"})
                return
            version = item["body"].get("version", 8)
            self.send_json(200, {"version": version, f"v{version}": item["body"]})
            return
        if path == "/api/v2/default/alerts":
            self.send_json(200, {"list": list(state["alerts"].values())})
            return
        if path.startswith("/api/v2/default/alerts/"):
            alert_id = unquote(path[len("/api/v2/default/alerts/"):])
            item = state["alerts"].get(alert_id)
            if item is None:
                self.send_json(404, {"message": "not found"})
                return
            self.send_json(200, item)
            return

        self.send_json(404, {"message": "unknown path"})

    def do_POST(self):
        parsed = urlparse(self.path)
        path = parsed.path
        if path == "/_test/reset-requests":
            state["requests"].clear()
            self.send_json(200, {"ok": True})
            return
        if path == "/_test/mutate":
            payload = self.read_json()
            remove_alert = payload.get("remove_alert")
            if remove_alert:
                for aid, alert in list(state["alerts"].items()):
                    if alert.get("name") == remove_alert:
                        del state["alerts"][aid]
            disable_alert = payload.get("disable_alert")
            if disable_alert:
                for alert in state["alerts"].values():
                    if alert.get("name") == disable_alert:
                        alert["enabled"] = False
            placeholder_dest = payload.get("placeholder_destination")
            if placeholder_dest and placeholder_dest in state["destinations"]:
                state["destinations"][placeholder_dest]["url"] = "https://example.invalid/replace-with-token"
            self.send_json(200, {"ok": True})
            return

        if not self.require_auth():
            return
        self.record("POST", path)
        body = self.read_json()

        if path == "/api/default/alerts/templates":
            state["templates"][body["name"]] = body
            self.send_json(200, body)
            return
        if path == "/api/default/alerts/destinations":
            state["destinations"][body["name"]] = body
            self.send_json(200, body)
            return
        if path == "/api/default/dashboards":
            dashboard_id = next_id("dash")
            state["dashboards"][dashboard_id] = {
                "dashboard_id": dashboard_id,
                "hash": f"hash-{dashboard_id}",
                "folder_id": "default",
                "body": body,
            }
            self.send_json(200, {"dashboard_id": dashboard_id})
            return
        if path == "/api/v2/default/alerts":
            alert_id = next_id("alert")
            stored = dict(body)
            stored["alert_id"] = alert_id
            state["alerts"][alert_id] = stored
            self.send_json(200, stored)
            return

        self.send_json(404, {"message": "unknown path"})

    def do_PUT(self):
        parsed = urlparse(self.path)
        path = parsed.path
        if not self.require_auth():
            return
        self.record("PUT", path)
        body = self.read_json()

        if path.startswith("/api/default/alerts/templates/"):
            name = unquote(path[len("/api/default/alerts/templates/"):])
            state["templates"][name] = body
            self.send_json(200, body)
            return
        if path.startswith("/api/default/alerts/destinations/"):
            name = unquote(path[len("/api/default/alerts/destinations/"):])
            state["destinations"][name] = body
            self.send_json(200, body)
            return
        if path.startswith("/api/default/dashboards/"):
            dashboard_id = unquote(path[len("/api/default/dashboards/"):])
            query = parse_qs(parsed.query)
            item = state["dashboards"].get(dashboard_id)
            if item is None:
                self.send_json(404, {"message": "not found"})
                return
            cleaned = dict(body)
            cleaned.pop("dashboardId", None)
            item["body"] = cleaned
            item["folder_id"] = query.get("folder", ["default"])[0]
            item["hash"] = f"hash-{state['next_id']}"
            state["next_id"] += 1
            self.send_json(200, {"dashboard_id": dashboard_id})
            return
        if path.startswith("/api/v2/default/alerts/"):
            alert_id = unquote(path[len("/api/v2/default/alerts/"):])
            stored = dict(body)
            stored["alert_id"] = alert_id
            state["alerts"][alert_id] = stored
            self.send_json(200, stored)
            return

        self.send_json(404, {"message": "unknown path"})


server = HTTPServer(("127.0.0.1", 0), Handler)
with open(ready_path, "w", encoding="utf-8") as handle:
    handle.write(str(server.server_address[1]))
server.serve_forever()
PY

python3 -u "$fixture/fake_openobserve.py" "$fixture/port" &
server_pid=$!

for _ in $(seq 1 50); do
  if [[ -s "$fixture/port" ]]; then
    break
  fi
  sleep 0.1
done
[[ -s "$fixture/port" ]] || fail 'fake OpenObserve server did not start'
port="$(cat "$fixture/port")"
base_url="http://127.0.0.1:${port}"

run_provision() {
  env \
    APP_ENV=testing \
    APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    DB_CONNECTION=sqlite \
    DB_DATABASE=:memory: \
    OPENOBSERVE_URL="$base_url" \
    OPENOBSERVE_EMAIL=fake-oo@local.test \
    OPENOBSERVE_PASSWORD=fake-oo-pass \
    NOTIFICATION_TELEGRAM_BOT_TOKEN=12345:fake-bot-token \
    NOTIFICATION_TELEGRAM_CHAT_ID=-100424242 \
    bash "$root/deploy/observability/provision.sh" "$@"
}

# 1. Help and invalid flags
run_provision --help > "$fixture/help.log"
grep -q -- '--verify' "$fixture/help.log" || fail '--help missing --verify'
grep -q -- '--dry-run' "$fixture/help.log" || fail '--help missing --dry-run'
if run_provision --unknown > "$fixture/err.log" 2>&1; then
  fail 'unknown flag unexpectedly succeeded'
fi
if run_provision --dry-run --verify > "$fixture/err.log" 2>&1; then
  fail 'combined --dry-run --verify unexpectedly succeeded'
fi

# 2. Dry run prints plan, hides secret token, sends 0 HTTP requests
run_provision --dry-run > "$fixture/dry.log"
grep -q 'Dry run:' "$fixture/dry.log" || fail 'dry-run missing header'
grep -q 'destination: javmeta_telegram -> https://api.telegram.org/bot<redacted>/sendMessage' "$fixture/dry.log" || fail 'dry-run missing redacted javmeta_telegram'
grep -q 'alert: javmeta_dependency_down' "$fixture/dry.log" || fail 'dry-run missing javmeta_dependency_down'
grep -q 'dashboard: JAVMETA Operations' "$fixture/dry.log" || fail 'dry-run missing dashboard'
if grep -q '12345:fake-bot-token' "$fixture/dry.log"; then
  fail 'dry-run leaked bot token'
fi
stats="$(curl -fsS "${base_url}/_test/stats")"
[[ "$(jq -r '.total_requests' <<<"$stats")" == "0" ]] || fail "dry-run sent HTTP requests: $stats"

# 3. First run creates everything (2 templates, 2 destinations, 10 dashboards, 20 alerts)
run_provision > "$fixture/run1.log"
grep -q 'Imported 10 dashboards and 20 alerts (created 10 dashboards, 20 alerts' "$fixture/run1.log" || fail "run1 output unexpected: $(cat "$fixture/run1.log")"
stats="$(curl -fsS "${base_url}/_test/stats")"
[[ "$(jq -r '.templates' <<<"$stats")" == "2" ]] || fail "expected 2 templates: $stats"
[[ "$(jq -r '.destinations' <<<"$stats")" == "2" ]] || fail "expected 2 destinations: $stats"
[[ "$(jq -r '.dashboards' <<<"$stats")" == "10" ]] || fail "expected 10 dashboards: $stats"
[[ "$(jq -r '.alerts' <<<"$stats")" == "20" ]] || fail "expected 20 alerts: $stats"

# 4. Second run is a no-op (0 POST, 0 PUT)
curl -fsS -X POST "${base_url}/_test/reset-requests" > /dev/null
run_provision > "$fixture/run2.log"
grep -q 'No changes: 10 dashboards and 20 alerts are already up to date.' "$fixture/run2.log" || fail "run2 did not report no change: $(cat "$fixture/run2.log")"
stats="$(curl -fsS "${base_url}/_test/stats")"
[[ "$(jq -r '.writes' <<<"$stats")" == "0" ]] || fail "second run performed writes: $stats"

# 5. Verify passes on a complete installation
run_provision --verify > "$fixture/verify-ok.log"
grep -q 'Verified 10 dashboards and 20 alerts: all present, enabled, and routed.' "$fixture/verify-ok.log" || fail "verify-ok output unexpected: $(cat "$fixture/verify-ok.log")"

# 6. Verify catches missing rule, disabled rule, and placeholder destination and exits non-zero
curl -fsS -X POST "${base_url}/_test/mutate" \
  -H 'Content-Type: application/json' \
  -d '{"remove_alert":"javmeta_dependency_down","disable_alert":"javmeta_api_p95_high","placeholder_destination":"javmeta_telegram"}' > /dev/null
if run_provision --verify > "$fixture/verify-fail.log" 2>&1; then
  fail '--verify unexpectedly exited zero on broken installation'
fi
grep -q 'javmeta_dependency_down' "$fixture/verify-fail.log" || fail "verify did not name missing rule: $(cat "$fixture/verify-fail.log")"
grep -q 'javmeta_api_p95_high' "$fixture/verify-fail.log" || fail "verify did not name disabled rule: $(cat "$fixture/verify-fail.log")"
grep -q 'javmeta_telegram' "$fixture/verify-fail.log" || fail "verify did not name placeholder destination: $(cat "$fixture/verify-fail.log")"

# 7. Re-running provision repairs drift and verify passes again
run_provision > "$fixture/repair.log"
run_provision --verify > "$fixture/verify-repaired.log"
grep -q 'Verified 10 dashboards and 20 alerts' "$fixture/verify-repaired.log" || fail 'verify failed after repair'

echo 'OK (7 observability provisioning scenarios against fake OpenObserve HTTP API)'

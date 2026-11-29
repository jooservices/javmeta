#!/usr/bin/env bash
# The service account may run only complete systemctl commands on its own units; nothing is changed by --print.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/../.." && pwd)"
script="$root/deploy/production/node/install-sudoers.sh"
fail() { echo "FAIL: $*" >&2; exit 1; }
export SERVICE_USER=xcrawler UNIT_PREFIX=xcrawler EXPORTER_UNIT=prometheus-node-exporter FPM_UNIT=php8.5-fpm NGINX_UNIT=nginx

primary="$(NODE_ROLE=primary bash "$script" --print)"
worker="$(NODE_ROLE=worker bash "$script" --print)"
grep -Fxq 'xcrawler ALL=(root) NOPASSWD: /usr/bin/systemctl restart xcrawler-horizon' <<< "$primary" || fail 'primary lacks the horizon restart rule'
grep -Fxq 'xcrawler ALL=(root) NOPASSWD: /usr/bin/systemctl start xcrawler-scheduler' <<< "$primary" || fail 'primary lacks the scheduler rule'
grep -Fq 'systemctl restart nginx' <<< "$primary" || fail 'primary lacks the nginx rule'
! grep -q 'scheduler\|nginx\|php8.5-fpm' <<< "$worker" || fail 'a worker may control the scheduler or the web stack'
grep -Fq 'xcrawler-node-sample.timer' <<< "$worker" || fail 'worker lacks the node sample timer'
! grep -Eq 'ALL=\(root\) NOPASSWD: (ALL|/usr/bin/systemctl \*)' <<< "$primary$worker" || fail 'a rule is wider than one unit'
[[ "$(wc -l <<< "$primary")" == "$(grep -c '^xcrawler ALL=(root) NOPASSWD: /usr/bin/systemctl [a-z-]* [a-zA-Z0-9@_.-]*$' <<< "$primary")" ]] || fail 'a rule is not a complete command'

if SERVICE_USER=root NODE_ROLE=primary bash "$script" --print 2>/dev/null; then fail 'root accepted as the service user'; fi
if SERVICE_USER=xcrawler NODE_ROLE=other bash "$script" --print 2>/dev/null; then fail 'unknown role accepted'; fi
if NODE_ROLE=primary bash "$script" 2>/dev/null; then fail 'applied without root'; fi
echo 'OK (5 sudoers scenarios)'

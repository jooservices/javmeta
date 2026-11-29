#!/usr/bin/env bash
# Shared fixture of the parity and fleet tests: a node built the way the wizard builds it, in a temporary directory.
# Expects $root and $fixture; defines build_node ROLE and the PARITY_* path overrides.
user="$(id -un)" group="$(id -gn)"
node="$fixture/node" units="$fixture/units" sudoers="$fixture/sudoers" fpm="$fixture/fpm" sites="$fixture/sites" enabled="$fixture/enabled" ca="$fixture/ca"
mkdir -p "$fixture/bin" "$units" "$sudoers" "$fpm" "$sites" "$enabled" "$ca"
# www-data is not a member of the fixture group on a build machine; every other `id` call is real.
cat > "$fixture/bin/id" <<STUB
#!/usr/bin/env bash
if [[ "\$*" == '-nG www-data' ]]; then echo "www-data $user"; exit 0; fi
exec /usr/bin/id "\$@"
STUB
printf '#!/usr/bin/env bash\nexit 1\n' > "$fixture/bin/sudo"
chmod +x "$fixture/bin/id" "$fixture/bin/sudo"
export PATH="$fixture/bin:$PATH"
export PARITY_UNIT_DIR="$units" PARITY_SUDOERS_DIR="$sudoers" PARITY_FPM_POOL_DIR="$fpm" PARITY_NGINX_AVAILABLE="$sites" PARITY_NGINX_ENABLED="$enabled" PARITY_CA_DIRECTORY="$ca"
args=(--target "$node" --service-user "$user" --service-group "$group" --ui-host ui.example.test --cc-host cc.example.test --gatekeeper 192.0.2.4)

build_node() {
  local role="$1" folder
  rm -rf -- "$node" "$units" "$sudoers" "$fpm" "$sites" "$enabled" "$ca"
  mkdir -p "$units" "$sudoers" "$fpm" "$sites" "$enabled" "$ca" "$node/releases/r1" "$node/shared"
  chmod 2750 "$node" "$node/releases" "$node/shared"
  for folder in app/private app/public framework/cache/data framework/sessions framework/views logs; do
    mkdir -p "$node/shared/storage/$folder"; chmod 2770 "$node/shared/storage/$folder"
  done
  export TARGET_DIR="$node" SERVICE_USER="$user" NODE_ROLE="$role" UNIT_PREFIX=xcrawler UI_HOST=ui.example.test CC_HOST=cc.example.test
  export GATEKEEPER_ADDRESS=192.0.2.4 PHP_BINARY=/usr/bin/php8.5 EMBEDDER_BIND=127.0.0.1 EMBEDDER_PORT=8000 FPM_UNIT=php8.5-fpm NGINX_UNIT=nginx EXPORTER_UNIT=prometheus-node-exporter
  # shellcheck source=deploy/lib/node-template.sh
  source "$root/deploy/lib/node-template.sh"
  sync_node_units "$root/deploy/production/node" "$units" "$role" xcrawler apply 0 >/dev/null
  bash "$root/deploy/production/node/install-sudoers.sh" --print > "$sudoers/xcrawler-units"
  if [[ "$role" == primary ]]; then
    render_node_template "$root/deploy/production/node/xcrawler-fpm.conf" "$fpm/xcrawler.conf"
    render_node_template "$root/deploy/production/node/xcrawler.nginx.conf" "$sites/xcrawler"
    ln -s "$sites/xcrawler" "$enabled/xcrawler"
  else
    mkdir -p "$units/xcrawler-scheduler.service.d"
    printf '[Unit]\nConditionPathExists=%s/shared/primary-role\n' "$node" > "$units/xcrawler-scheduler.service.d/worker-role.conf"
  fi
  {
    jq -r '(.options[] | select(.env == true and .required == true) | .key), (.services[] | select(.optional | not) | .fields[] | select((.setting == null or .env == true) and .required == true) | .key)' "$root/deploy/manifest.json" | sed 's/$/=value/'
    echo 'APP_KEY=base64:keykeykeykeykeykeykeykeykeykeykeykeykeykey='
    echo 'DB_PASSWORD=never-printed-secret'
  } > "$node/shared/.env"
  chmod 640 "$node/shared/.env"
  ln -s "$node/releases/r1" "$node/current"
  ln -s "$node/shared/.env" "$node/releases/r1/.env"
}

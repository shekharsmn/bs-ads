#!/usr/bin/env bash
# Prepare only the BS Ads listener. Application cutover uses deploy-prod.sh restart.
set -Eeuo pipefail
umask 077
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
STATE="$ROOT/.deployment"
CHECK=0
[[ "${1:-}" != --check ]] || CHECK=1
[[ $# == 0 || ( $# == 1 && $CHECK == 1 ) ]] || { echo 'Usage: bash deployment/setup-db-proxy.sh [--check]' >&2; exit 1; }
(( EUID == 0 )) || { echo 'Run as root.' >&2; exit 1; }
[[ -f "$STATE/compose.yaml" ]] || { echo 'Existing BS Ads deployment required.' >&2; exit 1; }
if (( ! CHECK )); then
    exec 9>"$STATE/deploy.lock"
    flock -n 9 || { echo 'Another BS Ads deployment is running.' >&2; exit 1; }
fi
TMP=$(mktemp -d "$STATE/proxy-XXXXXX")
CHANGED=0
STARTED=0
WAS_ACTIVE=0
WAS_ENABLED=0
OK=0
finish() {
    local status=$?
    trap - EXIT INT TERM
    set +e
    if (( STARTED && ! OK )); then
        if (( ! WAS_ACTIVE )); then systemctl stop bs-ads-db-proxy.socket bs-ads-db-proxy.service; fi
        if (( ! WAS_ENABLED )); then systemctl disable bs-ads-db-proxy.socket; fi
        if (( CHANGED )); then
            rm -f /etc/systemd/system/bs-ads-db-proxy.socket /etc/systemd/system/bs-ads-db-proxy.service
            systemctl daemon-reload
        fi
        echo 'Proxy setup failed; prior BS Ads proxy state restored.' >&2
    fi
    rm -rf -- "$TMP"
    exit "$status"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
docker network inspect bs-ads-private >"$TMP/network.json"
python3 "$ROOT/deployment/db_proxy.py" network "$TMP/network.json" "$TMP/settings.json"
BRIDGE=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["bridge"])' "$TMP/settings.json")
ip link show dev "$BRIDGE" >/dev/null
sed "s/@GATEWAY@/172.23.0.1/g; s/@BRIDGE@/$BRIDGE/g" "$ROOT/deployment/bs-ads-db-proxy.socket.template" >"$TMP/bs-ads-db-proxy.socket"
cp "$ROOT/deployment/bs-ads-db-proxy.service" "$TMP/bs-ads-db-proxy.service"
EXISTING=0
for unit in socket service; do
    target="/etc/systemd/system/bs-ads-db-proxy.$unit"
    [[ ! -L "$target" ]] || { echo "Refusing to replace a symlink: $target" >&2; exit 1; }
    if [[ -e "$target" ]]; then
        EXISTING=$((EXISTING + 1))
        cmp -s "$TMP/bs-ads-db-proxy.$unit" "$target" || { echo "Existing proxy unit differs: $target. Review it before replacing." >&2; exit 1; }
    fi
done
if (( CHECK )); then
    [[ $EXISTING == 2 ]] && cmp -s "$TMP/settings.json" "$STATE/db-proxy.json" || { echo 'BS Ads proxy setup or Docker network changed; rerun setup.' >&2; exit 1; }
    systemctl is-active --quiet bs-ads-db-proxy.socket
    exit 0
fi
[[ $EXISTING == 0 || $EXISTING == 2 ]] || { echo 'Incomplete existing proxy units; inspect manually.' >&2; exit 1; }
[[ -x /usr/lib/systemd/systemd-socket-proxyd ]]
systemd-analyze verify "$TMP/bs-ads-db-proxy.socket" "$TMP/bs-ads-db-proxy.service"
if (( EXISTING == 0 )); then
    [[ -z "$(ss -H -ltn 'sport = :3307')" ]] || { echo 'Port 3307 is already in use.' >&2; exit 1; }
    CHANGED=1
    STARTED=1
    install -m 644 "$TMP/bs-ads-db-proxy.socket" "$TMP/bs-ads-db-proxy.service" /etc/systemd/system/
    systemctl daemon-reload
else
    if systemctl is-active --quiet bs-ads-db-proxy.socket; then WAS_ACTIVE=1; fi
    if systemctl is-enabled --quiet bs-ads-db-proxy.socket; then WAS_ENABLED=1; fi
fi
STARTED=1
systemctl enable --now bs-ads-db-proxy.socket
# Load credentials privately from the existing app. Do not change its configuration.
docker compose -p bs-ads -f "$STATE/compose.yaml" exec -T --user 33:33 php php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.connections.mysql.host' => '172.23.0.1',
        'database.connections.mysql.port' => 3307,
        'database.connections.mysql.unix_socket' => '',
        'database.connections.mysql.url' => null]);
try {
    Illuminate\Support\Facades\DB::purge('mysql');
    $row = Illuminate\Support\Facades\DB::connection('mysql')->selectOne('select current_user() as identity');
    if ($row->identity !== 'bs_ads@localhost') throw new RuntimeException('Unexpected database identity');
} catch (Throwable $e) {
    fwrite(STDERR, "BS Ads proxy database authentication failed; application configuration unchanged.\n");
    exit(1);
}
echo "BS Ads proxy database authentication passed.\n";
PHP
install -m 600 "$TMP/settings.json" "$STATE/db-proxy.json"
OK=1
echo 'Proxy prepared. Run bash deploy-prod.sh restart to switch BS Ads without rebuilding images.'

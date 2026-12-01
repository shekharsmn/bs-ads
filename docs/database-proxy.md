# BS Ads database connection

BS Ads uses a private TCP listener instead of mounting MySQL's socket directory.
Ubuntu updates can recreate that directory when MySQL restarts, leaving containers
with a stale socket. The TCP connection avoids that stale mount; Laravel can
reconnect when MySQL becomes available again. A database outage can still interrupt
an in-flight request or job; normal queue retry and failure handling still apply.

The listener binds to `172.23.0.1:3307` on the existing `bs-ads-private` Docker
bridge interface. `systemd-socket-proxyd` forwards connections to `127.0.0.1:3306`.
MySQL keeps its current localhost binding and dedicated `bs_ads@localhost` account.
There are no database grants, schema changes or shared-service restarts.

## First rollout

After merging and pulling this release, run as root on the existing server:

```bash
cd /opt/bs-ads
bash deployment/setup-db-proxy.sh
bash deploy-prod.sh restart
```

Setup validates the existing bridge, checks for port conflicts, installs only
`bs-ads-db-proxy.socket` and `bs-ads-db-proxy.service`, and tests database
authentication from the running PHP container. Credentials are read privately
from Laravel. If setup fails, stop and inspect its message; do not change MySQL.
It restores prior proxy state and removes newly installed units on setup failure.
Identical setup can be repeated; conflicting units require manual inspection.

The restart uses existing images: **no builds or migrations**. It prepares
`DB_HOST=172.23.0.1`, `DB_PORT=3307`, and an empty `DB_SOCKET`, removes the socket
mounts from PHP, scheduler and worker services, then checks the connection before
maintenance mode. It keeps other environment settings, ports, storage and limits.
An explicit `DB_URL` must be absent or empty; it otherwise overrides transport
settings and the preflight rejects it.

After readiness succeeds, the script saves those transport settings to
`backend/.env`. Following deploys and restarts validate the proxy and retain the
TCP configuration automatically. The private `.deployment/db-proxy.json` records
which Docker network was validated. Do not delete it to bypass checks. Replacing
the Docker network requires an explicit review of the bridge and unit settings.

## Check status

```bash
bash deployment/setup-db-proxy.sh --check
systemctl status bs-ads-db-proxy.socket bs-ads-db-proxy.service --no-pager
journalctl -u bs-ads-db-proxy.socket -u bs-ads-db-proxy.service -n 50 --no-pager
docker compose -p bs-ads -f .deployment/compose.yaml ps
curl -fsS http://127.0.0.1:4280/up
```

The service starts on the first connection, so an inactive service with an active
socket before first use is normal. The socket is enabled at boot and ordered
after Docker. Binding to the bridge device prevents accepting connections arriving
through the public interface. Setup does not alter the host firewall.

Deployment logs and previous configuration are in the private release directory
printed by `deploy-prod.sh`. Cutover failures restore the old Compose and runtime
environment, and restart only the previous BS Ads services. The successfully
prepared proxy remains installed, as it was before cutover; this does not switch
the restored application away from its previous connection. Do not stop the proxy
while an active BS Ads release uses it. Host `mysqldump` backups still use MySQL's
UNIX socket independently of the containers.

## Automated checks

On Linux, with backend Composer dependencies installed:

```bash
python3 tests/test_db_proxy.py
sudo python3 tests/test_deploy_prod.py
python3 tests/test_db_proxy_recovery.py
```

The recovery test needs Docker, the local `mysql:8.0.46` image, PHP with PDO MySQL,
and systemd's socket activation tools. It starts and restarts only a disposable
test MySQL container using synthetic credentials and loopback ports 43326/43327,
then removes its container and volume. It verifies that the same Laravel process
reconnects through the same proxy process after database restart. It never uses
the application's `.env` or connects to production. Production verification must
check the actual bridge binding, worker readiness and login after cutover; do not
restart shared MySQL to rehearse the failure on the live host.

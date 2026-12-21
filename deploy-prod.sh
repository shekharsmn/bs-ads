#!/usr/bin/env bash
# Existing BS Ads Docker installation only. Deploy fast-forwards main before building.
set -Eeuo pipefail
umask 077

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
STATE="$ROOT/.deployment"
COMPOSE="$STATE/compose.yaml"
PROJECT=bs-ads
BUILDER=bs-ads-prod-builder-unlimited
MODE="${1:-deploy}"
APP=(php worker-core worker-audits worker-library worker-analysis scheduler web scraper)
WORKERS=(worker-core worker-audits worker-library worker-analysis scheduler)
MAINTENANCE=0
RUNTIME_CHANGED=0
BUILDER_USED=0
SUCCESS=0
PREVIOUS_APP=("${APP[@]}")
NEW_WORKERS=()
QUEUE_LAYOUT_UPGRADE=0
DB_PROXY=0
SOURCE_CHANGED=0

usage() {
    printf 'Usage: bash deploy-prod.sh [deploy|restart]\n\n'
    printf '  deploy   Pull main, build, back up DB, migrate, refresh caches, start BS Ads.\n'
    printf '  restart  Reload .env/caches and restart existing images (no builds/migrations).\n\n'
    printf 'Deploy requires a clean main checkout. No host PHP is needed.\n'
}
die() { printf 'Error: %s\n' "$*" >&2; exit 1; }
step() { printf '\n=== %s ===\n' "$*"; }
dc() { docker compose -p "$PROJECT" -f "$COMPOSE" "$@"; }
next() { docker compose -p "$PROJECT" -f "$RELEASE/compose.yaml" "$@"; }
artisan() { next run --rm --no-deps -T --user 33:33 php php artisan "$@"; }

cleanup() {
    local status=$?
    trap - EXIT INT TERM
    set +e
    if (( ! SUCCESS && RUNTIME_CHANGED )); then
        printf '\nDeployment failed. Restoring the previous BS Ads configuration.\n' >&2
        install -o 33 -g 33 -m 400 "$RELEASE/runtime.before.env" "$STATE/runtime.env"
        cp "$RELEASE/scraper.before.env" "$STATE/scraper.env"
        cp "$RELEASE/compose.before.yaml" "$COMPOSE"
        if (( SOURCE_CHANGED )); then cp -p "$RELEASE/source.before.env" "$ROOT/backend/.env"; fi
        if (( MAINTENANCE )); then
            if (( ${#NEW_WORKERS[@]} )); then next stop "${NEW_WORKERS[@]}"; fi
            dc up -d --no-deps --force-recreate "${PREVIOUS_APP[@]}"
            dc exec -T --user 33:33 php php artisan up
            printf 'Migrations were NOT reversed. Database backup: %s/database.sql\n' "$RELEASE" >&2
        fi
    fi
    if (( BUILDER_USED )); then
        # Stop only our builder, never Docker, PM2, Caddy, or another project.
        docker buildx stop "$BUILDER" >/dev/null 2>&1
    fi
    if (( status != 0 )); then
        printf 'Deployment failed; logs: %s\n' "${RELEASE:-$STATE}" >&2
    fi
    exit "$status"
}

build_image() {
    local name=$1 dockerfile=$2 context=$3
    step "Building $name (cached layers retained)"
    if docker buildx build --builder "$BUILDER" --load --file "$dockerfile" \
        --tag "bs-ads-$name:$RUN_ID" "$context" >"$RELEASE/build-$name.log" 2>&1; then
        return 0
    fi
    tail -n 35 "$RELEASE/build-$name.log" >&2
    return 1
}

healthy() {
    local ids=() states
    if (( DB_PROXY )); then
        systemctl is-active --quiet bs-ads-db-proxy.socket || { echo 'Readiness: BS Ads database proxy socket is stopped.'; return 1; }
    fi
    mapfile -t ids < <(dc ps -aq "${APP[@]}")
    (( ${#ids[@]} == ${#APP[@]} )) || { echo 'Readiness: expected containers are missing.'; return 1; }
    states=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}} {{.State.Running}} {{.State.OOMKilled}}{{if .State.Health}} {{.State.Health.Status}}{{end}}' "${ids[@]}") || return 1
    if grep -Ev '^[^ ]+ true false( healthy)?$' <<<"$states"; then return 1; fi
    curl -fsS --max-time 5 http://127.0.0.1:4280/up >/dev/null || { echo 'Readiness: HTTP /up failed.'; return 1; }
    timeout 15 docker compose -p "$PROJECT" -f "$COMPOSE" exec -T --user 33:33 -e "DEPLOY_SINCE=$STARTED" -e "DEPLOY_WORKERS=$READY_WORKERS" php php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$result = app(App\Services\OperationsReadinessService::class)->inspect();
$errors = $result['startup_warnings'] ?? [];
foreach (['database', 'cache'] as $probe) {
    if (! $result['checks'][$probe]['ok']) $errors[] = "$probe probe failed";
}
if (strtotime($result['checks']['heartbeats']['scheduler']['last_seen_at'] ?? '') < (int) getenv('DEPLOY_SINCE')) {
    $errors[] = 'scheduler startup heartbeat missing';
}
foreach (explode(' ', trim(getenv('DEPLOY_WORKERS'))) as $worker) {
    if ($worker !== '' && (int) Illuminate\Support\Facades\Cache::get('operations:worker-poll:'.$worker) < (int) getenv('DEPLOY_SINCE')) {
        $errors[] = "$worker startup signal missing";
    }
}
foreach ($errors as $error) fwrite(STDERR, "Readiness: $error\n");
exit($errors === [] ? 0 : 1);
PHP
}

main() {
    case "$MODE" in
        -h|--help) usage; return ;;
        deploy|restart) ;;
        *) usage >&2; die "Unknown mode: $MODE" ;;
    esac
    (( $# <= 1 )) || die 'Use only deploy or restart.'
    (( EUID == 0 )) || die 'Run as root on the BS Ads server.'
    for command in docker git python3 curl flock install timeout; do
        command -v "$command" >/dev/null || die "Missing command: $command"
    done
    for file in "$COMPOSE" "$ROOT/backend/.env" "$STATE/runtime.env" "$STATE/scraper.env"; do
        [[ -f "$file" ]] || die "Missing existing deployment file: $file"
    done
    docker compose version >/dev/null
    mkdir -p "$STATE/releases"
    # Prevent overlapping builds, migrations, and restarts for this app.
    # Retain the same lock when reloading a newly pulled deployment script.
    local pulled=0
    if [[ "${BS_ADS_PULL_PID:-}" == "$$" && -e /proc/$$/fd/9 && \
          /proc/$$/fd/9 -ef "$STATE/deploy.lock" ]]; then
        pulled=1
    else
        exec 9>"$STATE/deploy.lock"
    fi
    unset BS_ADS_PULL_PID
    flock -n 9 || die 'Another BS Ads deployment is running.'
    if [[ "$MODE" == deploy ]]; then
        local branch source_status before after
        branch="$(git -C "$ROOT" symbolic-ref --quiet --short HEAD)" || die 'Deploy requires the main branch.'
        [[ "$branch" == main ]] || die "Deploy requires main; current branch is $branch."
        source_status="$(git -C "$ROOT" -c core.fileMode=false status --porcelain --untracked-files=normal -- . ':(exclude).deployment')" || die 'Unable to verify the deployment source tree.'
        [[ -z "$source_status" ]] || die 'Refusing to deploy tracked or untracked source changes.'
        if (( ! pulled )); then
            before="$(git -C "$ROOT" rev-parse HEAD)"
            step 'Updating main from origin'
            # Source files must remain readable by the application user in the image.
            # Keep the private release/configuration umask outside this subshell.
            (umask 022; git -C "$ROOT" -c core.fileMode=false pull --ff-only --no-rebase origin main) || die 'Unable to fast-forward main; deployment stopped before building.'
            after="$(git -C "$ROOT" rev-parse HEAD)"
            [[ "$after" == "$(git -C "$ROOT" rev-parse FETCH_HEAD)" ]] || die 'Local main has commits outside origin/main; deployment stopped.'
            # Pull hooks or another local process may have changed build inputs
            # after the first cleanliness check, even when HEAD did not advance.
            source_status="$(git -C "$ROOT" -c core.fileMode=false status --porcelain --untracked-files=normal -- . ':(exclude).deployment')" || die 'Unable to verify the pulled deployment source tree.'
            [[ -z "$source_status" ]] || die 'Refusing to deploy source changes created during the pull.'
            if [[ "$before" != "$after" ]]; then
                # Execute the pulled script as well as building the pulled source.
                export BS_ADS_PULL_PID=$$
                exec bash "$ROOT/deploy-prod.sh" deploy
            fi
        fi
    fi
    local services
    services="$(dc config --services)"
    local service
    for service in worker-shopify worker-collection worker-reports; do
        if grep -Fxq "$service" <<<"$services"; then
            APP+=("$service"); WORKERS+=("$service"); PREVIOUS_APP+=("$service")
        elif [[ "$MODE" == deploy ]]; then
            APP+=("$service"); NEW_WORKERS+=("$service")
            if [[ "$service" != worker-shopify ]]; then QUEUE_LAYOUT_UPGRADE=1; fi
        fi
    done
    if (( QUEUE_LAYOUT_UPGRADE )) && [[ "$ROOT" == /opt/bs-ads ]]; then
        local available_kib
        available_kib=$(awk '/^MemAvailable:/ {print $2}' /proc/meminfo)
        (( available_kib >= 655360 )) || die 'Need at least 640 MiB available for the two new workers and host headroom.'
    fi
    RUN_ID="$(git -C "$ROOT" rev-parse --short=12 HEAD)-$(date -u +%Y%m%dT%H%M%SZ)-$$"
    RELEASE="$STATE/releases/$RUN_ID"
    mkdir -m 700 "$RELEASE"
    cp "$COMPOSE" "$RELEASE/compose.before.yaml"
    cp "$STATE/runtime.env" "$RELEASE/runtime.before.env"
    cp "$STATE/scraper.env" "$RELEASE/scraper.before.env"
    exec > >(tee -a "$RELEASE/deploy.log") 2>&1
    trap cleanup EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    if [[ -f "$STATE/db-proxy.json" ]]; then
        step 'Checking the BS Ads private database proxy'
        bash "$ROOT/deployment/setup-db-proxy.sh" --check || die 'BS Ads database proxy validation failed.'
        DB_PROXY=1
    fi

    local update_scraper=0 previous=''
    if [[ "$MODE" == deploy ]]; then
        command -v mysqldump >/dev/null || die 'Missing command: mysqldump'
        for file in deployment/Dockerfile.php deployment/Dockerfile.web deployment/php.ini deployment/fpm.conf; do
            [[ -f "$ROOT/$file" ]] || die "Missing build file: $file"
        done
        if [[ -f "$STATE/deployed-revision" ]]; then previous="$(cat "$STATE/deployed-revision")"; fi
        if [[ ! "$previous" =~ ^[0-9a-f]{7,40}$ ]] || \
            ! git -C "$ROOT" diff --quiet "$previous" HEAD -- services/meta-ad-library-scraper; then
            update_scraper=1
        fi
        docker buildx version >/dev/null
        if ! docker buildx inspect "$BUILDER" >/dev/null 2>&1; then
            docker buildx create --name "$BUILDER" --driver docker-container
        fi
        BUILDER_USED=1
        build_image php "$ROOT/deployment/Dockerfile.php" "$ROOT"
        build_image web "$ROOT/deployment/Dockerfile.web" "$ROOT"
        if (( update_scraper )); then
            build_image scraper "$ROOT/services/meta-ad-library-scraper/Dockerfile" "$ROOT/services/meta-ad-library-scraper"
        fi
        docker buildx stop "$BUILDER" >/dev/null
        BUILDER_USED=0
    fi

    step 'Preparing isolated BS Ads configuration'
    # This override retains the existing ports, networks, and storage.
    if [[ "$MODE" == deploy ]]; then
        dc config --no-env-resolution --format json >"$RELEASE/base.json"
    fi
    python3 - "$RELEASE/override.json" "$RUN_ID" "$MODE" "$update_scraper" "$RELEASE/base.json" <<'PY'
import json, sys
path, tag, mode, scraper, base_path = sys.argv[1:]
services = {}
if mode == 'deploy':
    for service in ['php', 'worker-core', 'worker-audits', 'worker-library', 'worker-analysis', 'scheduler']:
        services[service] = {'image': 'bs-ads-php:' + tag}
    services['worker-library']['stop_grace_period'] = '970s'
    services['web'] = {'image': 'bs-ads-web:' + tag}
    with open(base_path) as f: base = json.load(f)
    worker = dict(base['services']['worker-core'])
    worker.update({'image': 'bs-ads-php:' + tag, 'command': ['php','artisan','queue:work','--queue=shopify-sync','--timeout=90','--tries=5','--sleep=3','--max-time=3600'], 'stop_grace_period': '110s'})
    worker.pop('container_name', None)
    services['worker-shopify'] = worker
    for name, queues, timeout, grace in (
        ('worker-core', 'notifications,default', 350, 370),
        ('worker-collection', 'collection,collection-history', 350, 370),
        ('worker-reports', 'reports', 350, 370),
    ):
        definition = dict(base['services']['worker-core']) if name != 'worker-core' else {}
        definition.pop('container_name', None)
        definition.update({
            'image': 'bs-ads-php:' + tag,
            'command': (['php', '-d', 'memory_limit=256M'] if name == 'worker-collection' else ['php']) + ['artisan','queue:work','--queue='+queues,'--timeout='+str(timeout),'--sleep=3','--tries=3','--memory=160','--max-time=3600'],
            'stop_grace_period': str(grace) + 's',
        })
        services[name] = definition
    for name in ('worker-core', 'worker-collection', 'worker-reports', 'worker-shopify', 'worker-audits', 'worker-library', 'worker-analysis'):
        services[name]['environment'] = {**(services[name].get('environment') or {}), 'BS_ADS_QUEUE_WORKER': name}
    if scraper == '1': services['scraper'] = {'image': 'bs-ads-scraper:' + tag}
with open(path, 'w') as f:
    json.dump({'services': services, 'volumes': {'bootstrap-cache': {'name': 'bs-ads_bootstrap-cache-' + tag}}}, f)
PY
    if [[ "$MODE" == deploy ]]; then
        docker compose -p "$PROJECT" -f "$COMPOSE" -f "$RELEASE/override.json" \
            config --no-env-resolution --format json >"$RELEASE/merged.json"
        # Remove limits carried forward from the previous production Compose file.
        python3 - "$RELEASE/merged.json" "$RELEASE/compose.yaml" "${APP[@]}" <<'PY'
import json
import sys

source, destination, *names = sys.argv[1:]
with open(source) as f:
    compose = json.load(f)

for name in names:
    service = compose['services'][name]
    for key in ('cpus', 'cpu_count', 'cpu_percent', 'cpu_period', 'cpu_quota',
                'cpu_rt_period', 'cpu_rt_runtime', 'cpuset', 'mem_limit', 'memswap_limit'):
        service.pop(key, None)
    limits = (service.get('deploy') or {}).get('resources', {}).get('limits') or {}
    for key in ('cpus', 'memory'):
        limits.pop(key, None)

with open(destination, 'w') as f:
    json.dump(compose, f)
PY
        rm "$RELEASE/merged.json"
    else
        docker compose -p "$PROJECT" -f "$COMPOSE" -f "$RELEASE/override.json" \
            config --no-env-resolution >"$RELEASE/compose.yaml"
    fi
    if (( DB_PROXY )); then
        next config --no-env-resolution --format json >"$RELEASE/proxy-compose.json"
        python3 "$ROOT/deployment/db_proxy.py" compose "$RELEASE/proxy-compose.json" "$RELEASE/compose.yaml"
        cp -p "$ROOT/backend/.env" "$RELEASE/source.before.env"
        python3 "$ROOT/deployment/db_proxy.py" environment "$ROOT/backend/.env" "$RELEASE/source.next.env"
    fi
    next config --quiet
    # Never source .env in a shell or print credentials.
    RUNTIME_CHANGED=1
    if (( DB_PROXY )); then
        install -o 33 -g 33 -m 400 "$RELEASE/source.next.env" "$STATE/runtime.env"
    else
        install -o 33 -g 33 -m 400 "$ROOT/backend/.env" "$STATE/runtime.env"
    fi
    next run --rm --no-deps -T --user 33:33 -e "BS_ADS_DB_PROXY=$DB_PROXY" php php <<'PHP' >"$RELEASE/scraper.next.env"
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$database = config('database.connections.mysql');
$proxy = getenv('BS_ADS_DB_PROXY') === '1';
$transportValid = $proxy
    ? empty($database['unix_socket']) && $database['host'] === '172.23.0.1' && (int) $database['port'] === 3307 && empty($database['url'])
    : ($database['unix_socket'] ?? '') === '/var/run/mysqld/mysqld.sock';
if (!app()->environment('production') || config('app.debug') ||
    config('database.default') !== 'mysql' ||
    config('database.connections.mysql.database') !== 'bs_ads' ||
    config('database.connections.mysql.username') !== 'bs_ads' ||
    !$transportValid ||
    rtrim(config('app.url'), '/') !== 'https://sharkads.brandshark.in') {
    fwrite(STDERR, "Refusing to deploy: expected production settings and dedicated bs_ads database/user.\n");
    exit(1);
}
$app->make('encrypter'); // Reject missing or invalid keys before maintenance mode.
try {
    Illuminate\Support\Facades\DB::connection()->selectOne('select 1');
} catch (Throwable $e) {
    fwrite(STDERR, "Refusing to deploy: database connection preflight failed.\n");
    exit(1);
}
if (config('queue.default') !== 'database' || (int) config('queue.connections.database.retry_after') <= 950) {
    fwrite(STDERR, "Refusing to deploy: database queue retry_after must exceed the 950 second worker timeout.\n");
    exit(1);
}
$token = config('services.ad_library.token');
if ($token) echo 'SCRAPER_SERVICE_TOKEN='.$token.PHP_EOL;
$scraperProxy = config('services.ad_library.proxy');
if ($scraperProxy) {
    if (preg_match("/[\r\n']/", $scraperProxy)) {
        fwrite(STDERR, "Refusing to deploy: invalid Ad Library proxy URL.\n");
        exit(1);
    }
    echo "FACEBOOK_PROXY='".$scraperProxy."'".PHP_EOL;
}
PHP
    # Install even an empty file so removing the token cannot leave a stale
    # credential active. Do not retain the newly generated secret in releases.
    install -o root -g root -m 600 "$RELEASE/scraper.next.env" "$STATE/scraper.env"
    rm -f "$RELEASE/scraper.next.env"

    if (( QUEUE_LAYOUT_UPGRADE )); then
        step 'Previewing BS Ads queue compaction'
        artisan operations:compact-queues >"$RELEASE/queue-preview.json"
    fi
    step 'Pausing only BS Ads for cutover'
    MAINTENANCE=1
    dc exec -T --user 33:33 php php artisan down --retry=60
    dc stop "${WORKERS[@]}"
    if [[ "$MODE" == deploy ]]; then
        step 'Backing up bs_ads and running pending migrations'
        mysqldump --protocol=SOCKET --socket=/var/run/mysqld/mysqld.sock \
            --single-transaction --no-tablespaces --routines --triggers bs_ads >"$RELEASE/database.sql"
        artisan migrate --force --no-interaction
        artisan db:seed --class=AlertTemplateSeeder --force --no-interaction
        artisan shopify:replay-privacy
        if (( QUEUE_LAYOUT_UPGRADE )); then
            step 'Compacting BS Ads heartbeat and incremental queues'
            if ! artisan operations:compact-queues --apply >"$RELEASE/queue-compaction.json"; then
                die "Queue compaction failed. See $RELEASE/queue-compaction.json."
            fi
        fi
    fi
    step 'Refreshing caches and starting BS Ads'
    artisan config:cache
    artisan route:cache
    artisan view:cache
    cp "$RELEASE/compose.yaml" "$COMPOSE"
    STARTED="$(date +%s)"
    if [[ "$MODE" == restart ]]; then dc up -d --no-deps --force-recreate php web scraper
    else dc up -d --no-deps php web scraper; fi
    dc exec -T --user 33:33 php php artisan up
    local start_workers=("${WORKERS[@]}" "${NEW_WORKERS[@]}")
    READY_WORKERS=
    if [[ "$MODE" == deploy ]] || grep -Fxq worker-collection <<<"$services"; then
        for service in "${start_workers[@]}"; do
            if [[ "$service" == worker-* ]]; then READY_WORKERS+=" $service"; fi
        done
    fi
    dc up -d --no-deps --force-recreate "${start_workers[@]}"
    step 'Checking web, database, cache, scheduler and queues'
    local deadline=$((SECONDS + 120))
    while (( SECONDS < deadline )); do
        if healthy; then
            dc ps
            if (( DB_PROXY )); then
                # Commit the source configuration only after the new transport is healthy.
                SOURCE_CHANGED=1
                cp "$RELEASE/source.next.env" "$ROOT/backend/.env"
                rm -f "$RELEASE/source.next.env"
            fi
            if [[ "$MODE" == deploy ]]; then
                git -C "$ROOT" rev-parse HEAD >"$RELEASE/revision"
                cp "$RELEASE/revision" "$STATE/deployed-revision.next"
                mv "$STATE/deployed-revision.next" "$STATE/deployed-revision"
                # Apply host configuration only after the application deployment is healthy.
                # Install only our named retention job; never edit another application's cron.
                if [[ "$ROOT" == /opt/bs-ads && -f "$ROOT/deployment/bs-ads-backup-retention" ]]; then
                    install -o root -g root -m 644 "$ROOT/deployment/bs-ads-backup-retention" /etc/cron.d/bs-ads-backup-retention
                fi
            fi
            SUCCESS=1
            printf '\nBS Ads is ready. Release files: %s\n' "$RELEASE"
            return
        fi
        sleep 3
    done
    die 'BS Ads did not become ready; restoring the previous services.'
}

main "$@"

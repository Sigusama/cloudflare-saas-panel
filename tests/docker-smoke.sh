#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-only
set -eu
# Shell variables override Compose's --env-file. Keep the fixture on its own
# storage, port, database and image even when run from a deployment shell.
unset PANEL_DATA_DIR PANEL_PORT PANEL_IMAGE PANEL_SQLITE_IMAGE API_RATE_LIMIT \
    MYSQL_DATABASE MYSQL_USER MYSQL_PASSWORD MYSQL_ROOT_PASSWORD
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
temporary=$(mktemp -d)
environment_file="$temporary/smoke.env"
project="cf-panel-smoke-$(date +%s)-$$"
case "$project" in cf-panel-smoke-*) ;; *) exit 1;; esac
driver=${PANEL_SMOKE_DB:-mysql}
case "$driver" in
    mysql) compose_file=compose.yaml; image_var=PANEL_IMAGE ;;
    sqlite) compose_file=compose.sqlite.yaml; image_var=PANEL_SQLITE_IMAGE ;;
    *) echo 'PANEL_SMOKE_DB must be mysql or sqlite' >&2; exit 1 ;;
esac
cat > "$environment_file" <<'ENV'
PANEL_PORT=0
MYSQL_DATABASE=cf_panel_docker_preview
MYSQL_USER=cf_panel
MYSQL_PASSWORD=isolated-smoke-user-password
MYSQL_ROOT_PASSWORD=isolated-smoke-root-password
ENV
if [ "$driver" = sqlite ]; then
    mkdir "$temporary/data"
    printf 'PANEL_DATA_DIR=%s\n' "$temporary/data" >> "$environment_file"
fi
if [ -n "${PANEL_SMOKE_IMAGE:-}" ]; then
    printf '\n%s=%s\n' "$image_var" "$PANEL_SMOKE_IMAGE" >> "$environment_file"
else
    printf '\n%s=%s:local\n' "$image_var" "$project" >> "$environment_file"
fi
compose() {
    if [ -n "${PANEL_SMOKE_IMAGE:-}" ]; then
        docker compose --project-name "$project" --env-file "$environment_file" -f "$root/$compose_file" "$@"
    else
        docker compose --project-name "$project" --env-file "$environment_file" -f "$root/$compose_file" -f "$root/compose.build.yaml" "$@"
    fi
}
cleanup() {
    result=$?
    if [ "$result" -ne 0 ]; then compose logs --tail=80 || true; fi
    if [ "$driver" = sqlite ]; then
        compose exec -T --user root web chown -R "$(id -u):$(id -g)" /var/www/panel/storage || true
    fi
    compose down --volumes --remove-orphans || true
    rm -f "$environment_file"
    if [ "$driver" = sqlite ]; then rm -rf "$temporary/data" || true; fi
    rmdir "$temporary" || true
}
trap cleanup EXIT HUP INT TERM
compose config --quiet
if [ -n "${PANEL_SMOKE_IMAGE:-}" ]; then
    compose pull
    compose up -d --no-build --wait --wait-timeout 240
else
    compose up -d --build --wait --wait-timeout 240
fi
docker version --format 'Docker Engine {{.Server.Version}}'
docker compose version
compose exec -T web php --version
if [ "$driver" = mysql ]; then
    compose exec -T db mysql --version
else
    compose exec -T web php --ri pdo_sqlite
fi
host_port=$(compose port web 80 | head -n 1 | awk -F: '{print $NF}')
curl --fail --silent --show-error --max-time 10 "http://127.0.0.1:$host_port/health" > /dev/null
echo 'Published Web port is reachable from the Docker host.'
http_suite() {
    compose exec -T --user www-data \
        -e PANEL_TEST_WORK=/var/www/panel/storage/test-http \
        -e TEST_HTTP_ISOLATED=1 \
        -e PANEL_API_CAPTURE=1 \
        -e TEST_HTTP_URL=http://127.0.0.1:80 \
        -e TEST_INSTALL_DB_DRIVER="$driver" \
        -e TEST_INSTALL_DB_HOST=db -e TEST_INSTALL_DB_PORT=3306 \
        -e TEST_INSTALL_DB_NAME=cf_panel_docker_preview -e TEST_INSTALL_DB_USER=cf_panel \
        -e TEST_INSTALL_DB_PASSWORD=isolated-smoke-user-password \
        web php tests/http.php
}
state_digest() {
    compose exec -T --user www-data -e TEST_HTTP_ISOLATED=1 -e TEST_INSTALL_DB_DRIVER="$driver" web php tests/docker-state.php
}
http_suite
if [ "$driver" = sqlite ]; then test -s "$temporary/data/panel.sqlite3"; fi
before=$(compose exec -T web php -r 'require "app/bootstrap.php"; echo hash("sha256", Panel\Core\Config::read()["key"]);')
heartbeat_before=$(compose exec -T web php -r 'require "app/bootstrap.php"; $db=new Panel\Core\Database(Panel\Core\Config::read()["db"]); echo $db->value("SELECT value FROM settings WHERE name=?",["worker_heartbeat"]) ?: "";')
compose restart web worker
compose up -d --wait --wait-timeout 120
after=$(compose exec -T web php -r 'require "app/bootstrap.php"; echo hash("sha256", Panel\Core\Config::read()["key"]);')
test "$before" = "$after"
attempt=0
while [ "$attempt" -lt 30 ]; do
    heartbeat_after=$(compose exec -T web php -r 'require "app/bootstrap.php"; $db=new Panel\Core\Database(Panel\Core\Config::read()["db"]); echo $db->value("SELECT value FROM settings WHERE name=?",["worker_heartbeat"]) ?: "";')
    if [ -n "$heartbeat_after" ] && [ "$heartbeat_after" != "$heartbeat_before" ]; then break; fi
    attempt=$((attempt+1))
    sleep 1
done
test "$attempt" -lt 30
http_suite
# Replace the containers while retaining the database and private storage.
# Store test login material in private storage so the fresh Web container can log in.
state_before=$(state_digest)
compose down
compose up -d --wait --wait-timeout 240
state_after=$(state_digest)
test "$state_before" = "$state_after"
compose exec -T worker php bin/console.php health:worker
echo 'Container replacement retained database rows, administrator, encrypted credentials, application key and installation lock.'
http_suite
if [ -n "${PANEL_CONTRACT_DIR:-}" ]; then
    mkdir -p "$PANEL_CONTRACT_DIR"
    compose cp web:/var/www/panel/storage/test-http/api-contract.ndjson "$PANEL_CONTRACT_DIR/http.ndjson"
fi
# The integration suite drives its own fake-cloud Worker; avoid sharing the
# server-wide operational lock with this installation's heartbeat process.
compose stop worker
if [ "$driver" = mysql ]; then
    compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -u root -e "CREATE DATABASE cf_panel_docker_integration_test CHARACTER SET utf8mb4; GRANT ALL ON cf_panel_docker_integration_test.* TO '\''cf_panel'\''@'\''%'\'';"'
fi
compose exec -T -e TEST_DB_DRIVER="$driver" -e TEST_DB_HOST=db -e TEST_DB_PORT=3306 -e TEST_DB_NAME=cf_panel_docker_integration_test -e TEST_DB_USER=cf_panel -e TEST_DB_PASSWORD=isolated-smoke-user-password web php tests/run.php
echo "Docker checks passed for $driver, including Web install, API, restart, container replacement, Worker and PHP integration."

#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-only
set -eu
# Exercise an isolated, single-file deployment. Never use a developer's .env.
unset PANEL_DATA_DIR PANEL_PORT PANEL_IMAGE PANEL_SQLITE_IMAGE PANEL_REQUIRE_INSTALLED PANEL_WORKER_TIMEOUT API_RATE_LIMIT \
    MYSQL_DATABASE MYSQL_USER MYSQL_PASSWORD MYSQL_ROOT_PASSWORD \
    COMPOSE_FILE COMPOSE_PROFILES COMPOSE_ENV_FILES COMPOSE_DISABLE_ENV_FILE
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
driver=${PANEL_SMOKE_DB:-mysql}
case "$driver" in
    mysql|sqlite) ;;
    *) echo 'PANEL_SMOKE_DB must be mysql or sqlite' >&2; exit 1 ;;
esac
temporary=$(mktemp -d)
environment_file="$temporary/.env"
project="cf-panel-smoke-$(date +%s)-$$"
cp "$root/compose.yaml" "$temporary/compose.yaml"
export PANEL_PORT=0 PANEL_IMAGE="${PANEL_SMOKE_IMAGE:-$project:local}"
compose() {
    (cd "$temporary" && docker compose --project-name "$project" -f compose.yaml "$@")
}
cleanup() {
    result=$?
    if [ "$result" -ne 0 ]; then compose logs --tail=80 || true; fi
    if [ "$driver" = sqlite ]; then
        compose exec -T --user root web chown -R "$(id -u):$(id -g)" /var/www/panel/storage || true
    fi
    compose down --volumes --remove-orphans || true
    rm -f "$environment_file" "$temporary/compose.yaml"
    if [ "$driver" = sqlite ]; then rm -rf "$temporary/data" || true; fi
    rmdir "$temporary" || true
}
trap cleanup EXIT HUP INT TERM
compose config --quiet
if [ -n "${PANEL_SMOKE_IMAGE:-}" ]; then
    docker pull "$PANEL_IMAGE"
else
    docker build -t "$PANEL_IMAGE" "$root"
fi
if [ "$driver" = mysql ]; then
    compose run --rm init mysql
    grep -qx 'COMPOSE_PROFILES=mysql' "$environment_file"
    grep -qx 'PANEL_DATA_DIR=panel_storage' "$environment_file"
    grep -Eq '^MYSQL_PASSWORD=[0-9a-f]{64}$' "$environment_file"
    grep -Eq '^MYSQL_ROOT_PASSWORD=[0-9a-f]{64}$' "$environment_file"
    test "$(grep '^MYSQL_.*PASSWORD=' "$environment_file" | cut -d= -f2 | sort -u | wc -l)" -eq 2
    original=$(cksum < "$environment_file")
    compose run --rm init mysql
    test "$(cksum < "$environment_file")" = "$original"
    # Only the disposable preview database is accepted by the HTTP suite.
    sed -i 's/^MYSQL_DATABASE=cf_saas_panel$/MYSQL_DATABASE=cf_panel_docker_preview/' "$environment_file"
    unset PANEL_IMAGE PANEL_PORT
else
    test ! -e "$environment_file"
fi
compose up -d --no-build --wait --wait-timeout 240
test "$(stat -c %a "$environment_file")" = 600
grep -qx 'PANEL_PORT=0' "$environment_file"
if [ "$driver" = sqlite ]; then
    grep -Fxq 'PANEL_DATA_DIR=./data' "$environment_file"
    if grep -q '^MYSQL_' "$environment_file" || compose config --services | grep -qx db; then exit 1; fi
    unset PANEL_IMAGE PANEL_PORT
fi
env_digest=$(cksum < "$environment_file")
other_driver=mysql
if [ "$driver" = mysql ]; then other_driver=sqlite; fi
if result=$(compose run --rm init "$other_driver" 2>&1); then
    echo 'Initializer accepted a conflicting database choice.' >&2
    exit 1
fi
echo "$result" | grep -q 'Existing .env uses a different database'
test "$(cksum < "$environment_file")" = "$env_digest"
echo "Verified first-run .env for $driver."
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
        web sh -c 'export TEST_INSTALL_DB_PASSWORD="$DB_PASSWORD"; exec php tests/http.php'
}
state_digest() {
    compose exec -T --user www-data -e TEST_HTTP_ISOLATED=1 -e TEST_INSTALL_DB_DRIVER="$driver" web php tests/docker-state.php
}
http_suite
if [ "$driver" = sqlite ]; then test -s "$temporary/data/panel.sqlite3"; fi
before=$(compose exec -T web php -r 'require "app/bootstrap.php"; echo hash("sha256", Panel\Core\Config::read()["key"]);')
compose exec -T web php bin/console.php upgrade:check
if compose exec -T -e PANEL_STORAGE=/tmp/missing-panel -e PANEL_REQUIRE_INSTALLED=1 worker php bin/console.php health:worker; then
    echo 'Missing storage was accepted in upgrade mode.' >&2
    exit 1
fi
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
test "$(cksum < "$environment_file")" = "$env_digest"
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
compose exec -T -e TEST_DB_DRIVER="$driver" -e TEST_DB_HOST=db -e TEST_DB_PORT=3306 -e TEST_DB_NAME=cf_panel_docker_integration_test -e TEST_DB_USER=cf_panel web sh -c 'export TEST_DB_PASSWORD="$DB_PASSWORD"; exec php tests/run.php'
echo "Docker checks passed for $driver, including Web install, API, restart, container replacement, Worker and PHP integration."

#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-only
# Run with a locally built candidate and the public beta.64 image already present.
set -eu
umask 077
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
driver=${PANEL_SMOKE_DB:-mysql}
case "$driver" in mysql|sqlite) ;; *) exit 1;; esac
candidate=${PANEL_SMOKE_IMAGE:?Set PANEL_SMOKE_IMAGE to the locally built beta.65 image}
old=ghcr.io/sigusama/cloudflare-saas-panel:0.1.0-beta.64
unset PANEL_DATA_DIR PANEL_PORT PANEL_IMAGE PANEL_SQLITE_IMAGE API_RATE_LIMIT PANEL_WORKER_TIMEOUT PANEL_REQUIRE_INSTALLED \
    MYSQL_DATABASE MYSQL_USER MYSQL_PASSWORD MYSQL_ROOT_PASSWORD COMPOSE_FILE COMPOSE_PROFILES COMPOSE_ENV_FILES COMPOSE_DISABLE_ENV_FILE
project="panel-upgrade-$driver-$(date +%s)-$$"
tmp=$(mktemp -d)
compose() { (cd "$tmp" && docker compose -p "$project" -f compose.yaml "$@"); }
cleanup() {
    if [ -f "$tmp/compose.yaml" ]; then
        compose down --volumes --remove-orphans || return 1
    fi
    rm -rf "$tmp"
}
trap cleanup EXIT
if [ -n "${PANEL_PREVIOUS_COMPOSE:-}" ]; then
    cp "$PANEL_PREVIOUS_COMPOSE" "$tmp/previous.yaml"
else
    git -C "$root" show v0.1.0-beta.64:compose.yaml > "$tmp/previous.yaml"
fi
cp "$tmp/previous.yaml" "$tmp/compose.yaml"
export PANEL_PORT=0 PANEL_IMAGE="$old"
compose run --rm --pull never init "$driver"
unset PANEL_PORT PANEL_IMAGE
if [ "$driver" = mysql ]; then
    sed -i 's/^MYSQL_DATABASE=cf_saas_panel$/MYSQL_DATABASE=cf_panel_docker_preview/' "$tmp/.env"
fi
http() {
    compose exec -T --user www-data -e PANEL_TEST_WORK=/var/www/panel/storage/test-http \
        -e PANEL_API_CAPTURE="$1" -e TEST_HTTP_ISOLATED=1 -e TEST_HTTP_URL=http://127.0.0.1:80 \
        -e TEST_INSTALL_DB_DRIVER="$driver" -e TEST_INSTALL_DB_HOST=db -e TEST_INSTALL_DB_PORT=3306 \
        -e TEST_INSTALL_DB_NAME=cf_panel_docker_preview -e TEST_INSTALL_DB_USER=cf_panel \
        web sh -c 'export TEST_INSTALL_DB_PASSWORD="$DB_PASSWORD"; exec php tests/http.php'
}
digest() {
    sed 's/dirname(__DIR__)/getcwd()/' "$root/tests/docker-state.php" | \
        compose exec -T --user www-data -w /var/www/panel -e CHECK_UPGRADE_AUDIT=1 \
        -e TEST_HTTP_ISOLATED=1 -e TEST_INSTALL_DB_DRIVER="$driver" web php
}
compose up -d --pull never --wait --wait-timeout 240
compose exec -T web php bin/console.php version | grep -F '0.1.0-beta.64'
http 0
before=$(digest)
test -n "$before"
compose down
cp "$root/compose.yaml" "$tmp/compose.yaml"
sed -i '/^PANEL_IMAGE=/d' "$tmp/.env"
printf 'PANEL_IMAGE=%s\nPANEL_REQUIRE_INSTALLED=1\n' "$candidate" >> "$tmp/.env"
env_hash=$(cksum < "$tmp/.env")
compose up -d --pull never --wait --wait-timeout 240
test "$(cksum < "$tmp/.env")" = "$env_hash"
compose exec -T web php bin/console.php version | grep -F '0.1.0-beta.65'
compose exec -T web php bin/console.php upgrade:check
compose exec -T web php bin/console.php check
compose exec -T worker php bin/console.php health:worker
compose exec -T web php -r '$d=json_decode(file_get_contents("http://127.0.0.1/health"),true)["data"];exit($d["installed"] && $d["status"]==="ready" && $d["version"]===trim(file_get_contents("VERSION"))?0:1);'
test "$(digest)" = "$before"
echo "PASS $driver upgrade retained all beta.64 rows, credentials, snapshots, audit history, config and lock"
http 1
if [ -n "${PANEL_CONTRACT_DIR:-}" ]; then
    mkdir -p "$PANEL_CONTRACT_DIR"
    compose cp web:/var/www/panel/storage/test-http/api-contract.ndjson "$PANEL_CONTRACT_DIR/http.ndjson"
fi
echo "PASS $driver upgrade including administrator login and public API"

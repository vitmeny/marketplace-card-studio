#!/bin/sh
set -eu

STUDIO_DATA_DIR=$(mktemp -d)
export STUDIO_DATA_DIR
export OPENROUTER_BASE_URL=http://127.0.0.1:18081 OPENROUTER_API_KEY=fixture

php -S 127.0.0.1:18081 tests/provider.php > "$STUDIO_DATA_DIR/provider.log" 2>&1 &
provider_pid=$!
export STUDIO_WS_PORT=8081
PHP_CLI_SERVER_WORKERS=2 php -d display_errors=0 -d log_errors=1 -d upload_max_filesize=10M -d post_max_size=11M -S 127.0.0.1:18080 -t public public/router.php > "$STUDIO_DATA_DIR/web.log" 2>&1 &
web_pid=$!
php bin/worker.php > "$STUDIO_DATA_DIR/worker.log" 2>&1 &
worker_pid=$!
php bin/realtime.php > "$STUDIO_DATA_DIR/realtime.log" 2>&1 &
realtime_pid=$!
trap 'kill "$provider_pid" "$web_pid" "$worker_pid" "$realtime_pid" 2>/dev/null || :; rm -rf "$STUDIO_DATA_DIR"' EXIT
sleep 1
if ! php -d zend.exception_ignore_args=1 tests/http-flow.php; then
    cat "$STUDIO_DATA_DIR/provider.log" "$STUDIO_DATA_DIR/web.log" "$STUDIO_DATA_DIR/worker.log" "$STUDIO_DATA_DIR/realtime.log"
    exit 1
fi

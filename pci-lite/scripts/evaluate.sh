#!/usr/bin/env bash
# Linux disposable checkout only. No real data, credentials or production server.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
if [[ "${PCI_LITE_DISPOSABLE_CHECKOUT:-}" != "yes" || -f bootstrap/cache/config.php ]]; then
    echo "Set PCI_LITE_DISPOSABLE_CHECKOUT=yes in a fresh isolated checkout with no cached config." >&2
    exit 1
fi
output="${1:?specify an output JSON path outside the temporary directory}"
revision="${2:?specify exact revision or local-uncommitted}"
if [[ -e "$output" ]]; then echo "Refusing to overwrite evaluation results." >&2; exit 1; fi
work="$(mktemp -d)"
server=""
cleanup() {
    if [[ -n "$server" ]]; then kill -- "-$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true; fi
    rm -rf -- "$work"
}
trap cleanup EXIT
export APP_ENV=testing APP_DEBUG=false APP_URL=http://127.0.0.1:8765
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export DB_CONNECTION=sqlite DB_DATABASE="$work/evaluation.sqlite" DB_URL=
export CACHE_STORE=database SESSION_DRIVER=database SESSION_SECURE_COOKIE=false SESSION_HTTP_ONLY=true SESSION_SAME_SITE=lax
export SESSION_DOMAIN=null MAIL_MAILER=array QUEUE_CONNECTION=sync LOG_CHANNEL=single
touch "$DB_DATABASE"
php artisan migrate --force --no-interaction >"$work/migrate.log" 2>&1 || { echo "Disposable migration failed."; exit 1; }
php scripts/evaluation_fixture.php "$work" >"$work/fixture.log" 2>&1 || { echo "Fixture creation failed."; exit 1; }
# Refuse to contact an unrelated service already occupying the port.
python3 - <<'PYPORT'
import socket
with socket.socket() as sock:
    sock.bind(("127.0.0.1", 8765))
PYPORT
# Never bind to public addresses. Distinct process group for cleanup, including optional workers.
export PHP_CLI_SERVER_WORKERS="${EVALUATION_WORKERS:-1}"
if [[ "$PHP_CLI_SERVER_WORKERS" == 1 ]]; then unset PHP_CLI_SERVER_WORKERS; fi
setsid bash -c 'cd public; exec php -S 127.0.0.1:8765 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php' >"$work/server.log" 2>&1 &
server=$!
ready=0
for attempt in {1..50}; do
    kill -0 "$server" 2>/dev/null || { echo "Local server exited."; exit 1; }
    if curl --noproxy '*' --silent --fail http://127.0.0.1:8765/up >/dev/null; then ready=1; break; fi
    sleep .2
done
kill -0 "$server" 2>/dev/null || exit 1
[[ "$ready" == 1 ]] || { echo "Local server never became ready."; exit 1; }
if [[ "${EVALUATION_MODE:-http}" == "browser" ]]; then
    python3 scripts/evaluation_browser.py --fixture "$work/fixture.json" --output "$output" --revision "$revision"
else
    args=()
    if [[ "${EVALUATION_RACE:-0}" == 1 ]]; then
        [[ "${PHP_CLI_SERVER_WORKERS:-1}" -ge 2 ]] || { echo "Race requires multiple workers."; exit 1; }
        args+=(--race)
    fi
    python3 scripts/evaluation_http.py --fixture "$work/fixture.json" --output "$output" --revision "$revision" \
        --samples "${EVALUATION_SAMPLES:-20}" --p95-budget-ms "${EVALUATION_P95_BUDGET_MS:-0}" "${args[@]}"
fi

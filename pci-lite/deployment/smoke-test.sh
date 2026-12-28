#!/usr/bin/env bash
# Run only in a disposable localhost Compose project; never touch an existing deployment.
set -euo pipefail
umask 077
cd "$(dirname "$0")"
[[ "${PCI_LITE_DISPOSABLE_COMPOSE:-}" == yes && ! -e .env ]] || { echo "Refusing non-disposable environment"; exit 1; }
export COMPOSE_PROJECT_NAME="pci-lite-ci-$(python3 -c 'import secrets; print(secrets.token_hex(8))')"
tmp="$(mktemp -d)"
cleanup() {
    docker compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    rm -f .env
    rm -rf -- "$tmp"
}
trap cleanup EXIT
python3 init-secrets.py localhost
docker compose config --quiet
docker compose build app
docker compose up -d --wait db
docker compose run --rm migrate
docker compose up -d --wait app scheduler proxy
docker compose exec -T app php artisan pci-lite:deployment-check
docker compose exec -T proxy caddy validate --config /etc/caddy/Caddyfile
# Trust only the isolated Caddy CA, never disable TLS verification.
for attempt in {1..30}; do
    if docker compose cp proxy:/data/caddy/pki/authorities/local/root.crt "$tmp/root.crt" >/dev/null 2>&1 && \
       curl --noproxy '*' --silent --fail --cacert "$tmp/root.crt" https://localhost/up > /dev/null; then
        break
    fi
    sleep 2
done
curl --noproxy '*' --silent --fail --cacert "$tmp/root.crt" -D "$tmp/login.headers" -o "$tmp/login.html" https://localhost/login
grep -qi '^strict-transport-security:' "$tmp/login.headers"
grep -qi '^content-security-policy:' "$tmp/login.headers"
grep -qi '^x-content-type-options: nosniff' "$tmp/login.headers"
grep -qi '^cache-control:.*no-store' "$tmp/login.headers"
# Only the session cookie (not the XSRF cookie) should be HttpOnly.
python3 - "$tmp/login.headers" "$tmp/login.html" <<'PY'
from pathlib import Path
import sys
headers = Path(sys.argv[1]).read_text().lower()
cookies = [line for line in headers.splitlines() if line.startswith('set-cookie:') and 'xsrf-token=' not in line]
assert any('; secure' in c and '; httponly' in c and 'samesite=lax' in c for c in cookies), 'Secure session cookie missing'
assert 'https://localhost/login' in Path(sys.argv[2]).read_text(), 'HTTPS form URL missing'
PY
status="$(curl --noproxy '*' -s -o /dev/null -w '%{http_code}' http://localhost/login)"
[[ "$status" == 308 || "$status" == 301 ]]
status="$(curl --noproxy '*' -s --cacert "$tmp/root.crt" -o /dev/null -w '%{http_code}' -X POST https://localhost/login)"
[[ "$status" == 419 ]]
for path in /.env /storage/private/example.txt /composer.json; do
    status="$(curl --noproxy '*' -s --cacert "$tmp/root.crt" -o /dev/null -w '%{http_code}' "https://localhost$path")"
    [[ "$status" == 403 || "$status" == 404 ]]
done
docker compose exec -T -e PCI_LITE_DISPOSABLE_COMPOSE=yes app php deployment/persistence-probe.php write
docker compose exec -T app php artisan pci-lite:monitor
# Query metadata only; never show credentials or dump any data.
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -u root -N -B -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '\''pci_lite'\'' AND TRIGGER_NAME IN ('\''security_audit_no_update'\'','\''security_audit_no_delete'\'','\''remediation_events_no_update'\'','\''remediation_events_no_delete'\'')"' | grep -qx 4
# Assert runtime DB account cannot perform schema DDL, even on its own schema.
docker compose exec -T -e PCI_LITE_DISPOSABLE_COMPOSE=yes app php deployment/check-runtime-grants.php
docker compose restart app
docker compose up -d --wait app scheduler proxy
docker compose exec -T app php artisan pci-lite:deployment-check
docker compose exec -T -e PCI_LITE_DISPOSABLE_COMPOSE=yes app php deployment/persistence-probe.php read
echo 'Compose smoke passed: migration, HTTPS, CSRF, secure cookie, headers, storage denial, monitoring, triggers, runtime DDL denial and restart.'

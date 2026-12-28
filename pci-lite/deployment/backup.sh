#!/usr/bin/env bash
# Consistent offline backup. Requires screened age installation and a verified public recipient.
# Operator must schedule maintenance, stop all external writers and ensure no migration is running.
set -euo pipefail
umask 077
cd "$(dirname "$0")"
[[ "${PCI_LITE_MAINTENANCE_APPROVED:-}" == yes && -f .env ]] || {
    echo "Explicit maintenance approval and an existing deployment are required."; exit 1;
}
command -v age >/dev/null
[[ $# == 2 && "$1" == age1* ]] || { echo "Usage: backup.sh AGE_PUBLIC_RECIPIENT /protected/path/backup.tar.age"; exit 1; }
recipient="$1"
output="$(realpath -m "$2")"
[[ "$output" == *.tar.age && ! -e "$output" && ! -e "$output.sha256" ]] || exit 1
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
# No runtime writes between dump and evidence snapshot. Services remain stopped until explicitly restarted.
docker compose stop proxy scheduler app
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -u root --single-transaction --no-tablespaces --triggers --set-gtid-purged=OFF pci_lite' > "$tmp/database.sql"
docker compose run --rm --no-deps -T app tar -czf - -C /var/www/html/storage app/private > "$tmp/evidence.tar.gz"
cp .env "$tmp/deployment.env"
tar -C "$tmp" -cf - database.sql evidence.tar.gz deployment.env | age -r "$recipient" -o "$tmp/encrypted.age"
# Avoid overwriting previous backups, including on unexpected name collision.
( set -o noclobber; cat "$tmp/encrypted.age" > "$output" )
( set -o noclobber; sha256sum "$output" > "$output.sha256" )
echo "Encrypted backup and checksum created. Verify/transfer off-host, then explicitly restart services."

#!/bin/sh
# Runs only when the official MySQL image initializes an empty volume.
set -eu
case "$MYSQL_RUNTIME_PASSWORD" in *[!a-f0-9]*|'') exit 1 ;; esac
[ "${#MYSQL_RUNTIME_PASSWORD}" -eq 64 ] || exit 1
# Password is generated hex and not displayed; root credential passed via environment.
MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql --protocol=socket -u root <<SQL
CREATE USER 'pci_app'@'%' IDENTIFIED BY '$MYSQL_RUNTIME_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON pci_lite.* TO 'pci_app'@'%';
SQL

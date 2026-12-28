#!/usr/bin/env python3
"""Create a protected local Compose environment. Never print secret values."""
import argparse
import base64
import os
import re
import secrets
from pathlib import Path

parser = argparse.ArgumentParser()
parser.add_argument("hostname", help="localhost for isolated demo; public DNS name for authorized host")
parser.add_argument("--public", action="store_true", help="Explicitly bind ports to all host interfaces")
args = parser.parse_args()
host = args.hostname.lower()
if host != "localhost" and not re.fullmatch(r"(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?", host):
    parser.error("Use localhost or a DNS hostname only (no paths, IPs, wildcard or scheme).")
if args.public and host == "localhost":
    parser.error("Do not publish a localhost-only deployment.")
path = Path(__file__).resolve().parent / ".env"
data = {
    "DEPLOY_HOST": host,
    "DEPLOY_BIND": "0.0.0.0" if args.public else "127.0.0.1",
    "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
    "MYSQL_ROOT_PASSWORD": secrets.token_hex(32),
    "MYSQL_MIGRATION_PASSWORD": secrets.token_hex(32),
    "MYSQL_RUNTIME_PASSWORD": secrets.token_hex(32),
}
try:
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as handle:
        handle.write("".join(f"{key}={value}\n" for key, value in data.items()))
except FileExistsError:
    parser.error("Deployment secret file already exists. Never regenerate keys for existing data.")
print("Protected deployment environment created. Back it up securely; do not commit it.")

# PCI-Lite — deployment and operational readiness

Proposed single-host Docker Compose architecture, built on verified Phase 12
commit 50cc33fb97da6d85bd72f830e12b0338c942b581 (337 tests, 2,809 assertions,
7 live HTTP cases). This is not a certification, a managed hosting setup or an
authorization to process real cardholder data. Use synthetic data only until an
independent assessment, security review and data-handling policy are approved.

## Design

- Caddy terminates HTTPS, redirects HTTP, restricts framing and scripts, sends
  security headers and proxies to Apache over a private Docker edge network.
  Laravel trusts only the explicit Caddy IPv4 address; no wildcard proxies.
- Apache exposes only public/ on an unprivileged port. PHP runs as www-data,
  source is root-owned, no Docker socket, no container privileges, no published
  application port. Inline styles remain allowed because Blade uses inline CSS;
  scripts are disabled by CSP. Review browser rendering after any frontend change.
- MySQL 8.4 uses an unpublished backend network and a named database volume.
  The migration account has schema DDL; routine application/scheduler access
  uses a separate DML-only user. Existing triggers protect audit/remediation
  history; verification of triggers is in smoke CI. This is not protection from
  a privileged database administrator or host attacker. The MySQL setting
  log_bin_trust_function_creators permits schema-scoped trigger creation by the
  migrator without global SUPER; do not give runtime the migrator credential.
- Shared persistent private evidence volume is not served by Apache; encrypted
  evidence and MFA secrets depend on preserving APP_KEY. Database and evidence
  volume must be recovered together. No public storage symlink.
- DB-backed encrypted sessions and DB cache/locks support the existing MFA,
  access changes and monitor logic. The scheduler runs independently once per
  deployment. Real ClamAV is installed and signatures have their own volume;
  a trusted operator must initialize/update signatures and scan quarantined
  evidence. The app deliberately does not release unscanned files.
- Existing Render Dockerfile/blueprint is retained unchanged for compatibility.
  It remains a disposable demo configuration and must not be used for this
  production profile. New Dockerfile.production is separate. Do not enable
  automatic deployments on a real host without approval.

## Prerequisites

Linux host, current patched Docker Engine/Compose with --wait, Python 3,
curl, a domain you control for public TLS, inbound firewall policy, outbound
registry/package/ACME/ClamAV connectivity, encrypted host disks, adequate
memory for MySQL + PHP + ClamAV (start with 4 GB RAM for pilot measurement,
not a proven capacity), time sync, monitoring and backup storage.
Avoid host subnet conflicts with 172.29.17.0/24. The dynamic pool is
172.29.17.128/25, reserving 172.29.17.2 for Caddy independently of startup order.
If changed, update the subnet, dynamic pool, proxy address and trusted-proxy setting together. Single host is a single point of
failure; no multi-host availability claim. Pin reviewed image digests and
scan actual builds before publishing a pilot release; version family tags are
currently used deliberately to allow patch updates. No hosting provider chosen.

## Local TLS demonstration

From a clean authorized checkout of the Phase 13 branch:

```sh
cd pci-lite/deployment
python3 init-secrets.py localhost
docker compose config --quiet
docker compose build app
docker compose up -d --wait db
docker compose run --rm migrate
docker compose up -d --wait app scheduler proxy
docker compose exec -T app php artisan pci-lite:deployment-check
```

This initializes a clean DB, no seed/demo accounts. Bind defaults to loopback;
open https://localhost only after trusting the isolated Caddy local CA using
the documented platform procedure. Never bypass TLS verification. Use
`docker compose cp proxy:/data/caddy/pki/authorities/local/root.crt local-root.crt`
and verify its fingerprint via a trusted channel. Do not trust it beyond the demo
environment. For publicly authorized deployment use
`python3 init-secrets.py your-approved-domain.example --public` only on the
intended host; configure DNS and firewall first. Public certificate issuance
requires a real registered domain. Never regenerate .env over an existing
database or change APP_KEY without a tested key rotation/migration plan.
The script creates owner-only .env; no values printed. Docker host/root users
can inspect container environments, so Docker access is privileged. Move
secrets into organization-managed secret storage before institutional use.
Do not run or share unredacted docker compose config, inspect, or logs.

## Trusted operator setup

```sh
docker compose exec app php artisan pci-lite:create-user operator@example.test --role=administrator
docker compose exec app php artisan pci-lite:account operator@example.test enroll-mfa
# Log in with MFA and create a synthetic institution via UI; the creator is automatically assigned.
# Use the trusted CLI to assign other approved users when needed.
docker compose exec app php artisan pci-lite:institutions
docker compose exec app php artisan pci-lite:membership another-approved-user@example.test 1 grant
docker compose run --rm scanner-update
docker compose exec -T app php artisan pci-lite:monitor
docker compose exec -T app php artisan schedule:list
```

Replace the example address and ID, verify identity out-of-band, never share
activation/recovery codes in chat, Git, logs or screenshots. Operator CLI and
Docker daemon access are highly privileged; require named accounts, SSH MFA,
approval and recorded operations. The app is not a self-registration service.
For new evidence, operator runs `pci-lite:evidence ID scan` inside app after
signatures are current; confirm known clean and controlled approved benign test
files in staging. Schedule freshclam updates from host, alert on failure;
no fake clean fallback. Avoid concurrent scans of large files on small hosts.

## Release and rollback

Before upgrade make a consistent encrypted backup, record prior image digest
and exact commit, pause proxy/app/scheduler, build reviewed image, run migration
one-shot, restart only after success, execute smoke and readiness validation.
Never run migrate:fresh, db:wipe, docker compose down -v or automatic rollback
against real data. Migrations may be irreversible; recover verified database,
private evidence and key together in a new environment if rollback is necessary.
Make a follow-up decision on DNS cutover after verification.

## Backup and recovery

Choose an age public recipient controlled by authorized recovery personnel and
store its private recovery key independently. Install vetted age on host.
Protect the temporary location with encrypted disk, use approved maintenance
window and prohibit external writers/migrations. The following command stops
web traffic and scheduler, takes consistent MySQL + encrypted evidence archive
and includes protected deployment.env, encrypts bundle, creates checksum. It
does not restart services or upload anywhere. Destination directory must
already exist with restrictive permissions.

```sh
PCI_LITE_MAINTENANCE_APPROVED=yes bash backup.sh AGE_PUBLIC_RECIPIENT /protected/backup.tar.age
# Verify checksum, securely copy encrypted bundle off-host, record catalog/date.
docker compose up -d --wait app scheduler proxy
```

Keep encrypted copies off-host, verify age decryptability and choose approved
retention. Restore drill only to a separate isolated fresh host/project:
verify checksum, decrypt with authorized private key to owner-only directory,
review archive members, restore saved .env with original key and DB credentials
but set isolated hostname/bind, initialize new DB (do not migrate yet),
import database.sql through trusted root console without printing credentials,
extract evidence.tar.gz into the fresh app volume at storage/ as www-data,
clear restored sessions/cache/cache_locks before exposing service, verify data
counts and audit triggers, confirm authorized MFA/evidence decryption and
readiness, test logout and backup recovery. Do not direct restored services at
the original DB or copy the original production DNS binding into staging.
Remove temporary plaintext via approved secure-storage procedure. Never copy
the recovery key into backup. Record recovery point/time; propose RPO 24h,
RTO 4h for pilot, not commitments until demonstrated.

## Monitoring and release criteria

`/up` is minimal liveness, not database readiness. Container readiness command
rejects debug/non-HTTPS/non-encrypted-session config, unexpected runtime DB
identity, unavailable schema, cache lock failure or private disk failure.
Check `docker compose ps` and monitor container restart/health, disk usage,
MySQL backup age, certificate expiry, time synchronization, signature age and
monitoring_status freshness. No query strings in Apache access logs; forward
operational and security logs to access-controlled off-host monitoring with
retention. Internal app alerts are not an external SIEM.

CI workflow runs exact branch in disposable Linux with local TLS and MySQL:
migration, readiness, HTTPS redirects, headers, secure cookies, CSRF, private
paths, monitoring command, audit triggers, DDL denial, container restart.
Full Phase 12 SQLite regression remains a separate job. Compose CI is not a
production rollout. No actual external domain or TLS verification beyond
the localhost certificate is implied.

Release gate (record evidence, owner, date and result):

| Gate | Required evidence |
|---|---|
| CI | 337 baseline + new tests, HTTP suite and Compose smoke passed |
| Supply chain | audited locked dependencies, base image digests, vulnerability scan |
| Production data | real database transaction/race checks; no cardholder data, approved scope |
| TLS | trusted public certificate, external HTTPS, secure cookies, reverse-proxy trust |
| Evidence | real scanner/signatures, storage encryption, retention and access review |
| Recovery | encrypted off-host backup and successful isolated restore; measure RTO/RPO |
| Monitoring | scheduler, external alert delivery, audit export, patch process, disk capacity |
| Usability | browser and accessibility tests + dissertation evaluation |
| Security | independent staging review and no unresolved critical/high findings |

Phase 12 load-scale/concurrent MFA/browser tests were prepared but not yet run.
This phase does not imply those gates have passed.

References: https://caddyserver.com/docs/automatic-https ;
https://docs.docker.com/compose/how-tos/startup-order/ ;
https://dev.mysql.com/doc/refman/8.4/en/mysqldump-sql-format.html .

# PCI-Lite

PCI-Lite is a Laravel web application MVP for organising PCI DSS readiness work. It records institutions, assessment outcomes and evidence, calculates an internal score, and exports assessment results.

> PCI-Lite is an assessment management aid. It does not certify PCI DSS compliance or replace an applicable validation programme or an authorised assessor.

## Deployment (Phase 13)

For the separate proposed single-host TLS/MySQL container profile, see
[deployment and operational readiness](docs/DEPLOYMENT.md). The production
Dockerfile is `Dockerfile.production`; the legacy Render demo remains
unchanged. Complete all release gates before public or institutional use.

## Run locally

Requires PHP 8.4.1+ for the current lockfile and Composer (the Symfony dependencies require PHP 8.4.1 or later).

```bash
cd pci-lite
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan pci-lite:create-user you@example.test --role=administrator
php artisan pci-lite:account you@example.test enroll-mfa
php artisan pci-lite:institutions
# Replace 1 with the intended demo institution ID from the list.
php artisan pci-lite:membership you@example.test 1 grant
php artisan serve
```

The create-user command prompts for a name and hidden password/confirmation. Use a unique strong password, not a demo password. Open [http://localhost:8000](http://localhost:8000), sign in with your newly provisioned account, activate MFA using the one-time token and verify the authenticator code. Save the displayed recovery codes offline. SQLite is the local default, so no database server is needed. Seed records are demonstration data and can be created again safely with `php artisan db:seed`.

Run tests with `php artisan test`.

## MVP workflow

1. Register an institution.
2. Create an assessment. The app creates one result row for each seeded control.
3. Record a status and optional note for each control.
4. Upload files as evidence linked to the assessment and (optionally) a control.
5. Review the dashboard/report and export assessment results as CSV.

Evidence uploads use Laravel's local private disk. Set `FILESYSTEM_DISK` and storage permissions deliberately for a production deployment; configure private object storage before using real audit materials.

The included Render blueprint uses SQLite for a disposable demo. Its filesystem is not a durable production database: use a managed database or a properly configured persistent disk before relying on hosted records.

## Architecture

- **Views:** server-rendered Blade templates with responsive CSS.
- **Application:** Laravel routes, validated controllers, Eloquent models and a shared `ComplianceScoringService`.
- **Persistence:** migrations for institutions, controls, assessments, results and evidence; SQLite in development.
- **Reports:** the HTML summary and CSV export read persisted results and share the backend scoring definition.

See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for architecture decisions, scoring rules and production hardening.

## Security and scope

This is an early MVP, not suitable for production use with sensitive cardholder data. Phase 1 adds session authentication and Phase 2 adds global role-based authorization. Phase 3 introduces explicit institution membership for institution-owned records, including reports and evidence. Phase 4 introduces structured application audit events and append-only database triggers. Phase 5 adds required TOTP MFA, recovery codes, suspension, and session revocation. Password recovery, centralized log retention/review, production scanner provisioning and deployment-grade file delivery remain unverified. Keep the app private, use synthetic evidence only, and do not deploy beyond a trusted demo until the remaining controls are implemented and tested.

### Authentication configuration

Database-backed sessions default to 15 minutes of inactivity, encrypted payloads, HttpOnly and SameSite=Lax cookies. On local HTTP, keep SESSION_SECURE_COOKIE=false; on HTTPS deployments set it to true. Existing .env files must be updated explicitly, followed by php artisan config:clear (or config:cache in deployment). Keep APP_KEY stable and secret. The login limiter requires a shared cache with atomic locks in multi-worker deployments; the database cache is the demo default.

There is deliberately no public registration, password-reset endpoint, or remember-me feature. The console account command is intended for a trusted local operator. Hosted provisioning, real email verification and password recovery are later phases. Phase 5 requires MFA and supports account suspension. Review runtime cookie and session behavior separately from PHPUnit feature tests.

### Phase 2: role-based access

Run migrations on a disposable development database before testing. Existing users become viewers by default; no account is promoted automatically. Only a trusted server operator can assign a role. Explicitly select the initial administrator and other roles:

```bash
php artisan pci-lite:create-user admin@example.test --role=administrator
php artisan pci-lite:create-user assessor@example.test --role=assessor
php artisan pci-lite:set-role member@example.test reviewer
```

The last command asks for confirmation. Without --role, new accounts are viewers. Roles are global and are checked on the server, not accepted from browser input. Administrator manages institutions and destructive actions; assessor writes assessments and uploads evidence; reviewer downloads and reviews other users' evidence and exports CSV; viewer reads only. Administrator has the explicit permissions of the other roles but cannot review their own evidence. Existing uploads without recorded uploader identity are flagged as legacy and must be re-uploaded before independent review; historical database values are preserved.

Run php artisan test --filter=RoleAuthorizationTest and php artisan test. Keep this prototype private until the remaining production controls are implemented and validated.

### Phase 3: institution isolation

Role permission determines **what** a user can do, and institution membership determines **where**. Both are required. The shared control catalogue is not institution-specific. Administrators have no bypass for existing institution records. A new institution grants membership only to its creating administrator, in the same database transaction.

The migration adds an empty membership table; no users are assigned access to existing institutions automatically. Back up the database before applying migrations, and explicitly provision each intended membership, using trusted server access:

```bash
php artisan migrate
php artisan pci-lite:institutions
php artisan pci-lite:membership assessor@example.test 1 grant
php artisan pci-lite:membership assessor@example.test 1 revoke
```

Replace the email and ID with the intended user and institution. The membership command prompts for confirmation. Multiple memberships are supported; a user's global role applies to all assigned institutions. New or unassigned users see an empty institution workspace. A membership change takes effect on subsequent requests without requiring re-login. Users cannot grant themselves access through the web UI.

Lists, dashboard counts and scores, submitted parent IDs, direct links, downloads and exports are checked against membership. Foreign and missing route records return 404 for authenticated users; insufficient role permission on an assigned record returns 403. An assessment's institution cannot be changed after creation. Generic private-disk file serving is disabled; evidence is downloaded only through its authorized record route.

Run `php artisan test --filter=InstitutionIsolationTest` and the full test suite before using the feature. This is application-layer isolation, not database row-level security. Never use real cardholder data. Already downloaded files or an in-flight request cannot be recalled by a membership change; concurrent revocation and production infrastructure require additional validation.

### Phase 4: security audit logging

Run the new migration before starting the app. SQLite and MySQL/MariaDB are supported by the audit migration; other drivers deliberately fail. The app records security events to `security_audit_logs`, separate from Laravel's diagnostic logs. Successful database mutations and their audit rows commit together. Reads prepare an audit row before data is sent; a successful download event indicates authorization/response preparation, not that every byte arrived.

To read recent logs, use a trusted server account (no public or administrator web endpoint):

```bash
php artisan pci-lite:audit --limit=100
php artisan test --filter=SecurityAuditLogTest
php artisan test
```

Log access is logged; limit is 1–1000. Audit rows have no cascading foreign keys, and triggers reject updates and deletes (and SQLite replacement of existing IDs). Never use `migrate:rollback`, `migrate:fresh` or direct schema changes on a live audit store. The database owner can still bypass application protections. The runtime database principal should not have DDL, truncate, or audit UPDATE/DELETE privileges; deploy migrations with a separate privileged account. SQLite cannot enforce equivalent principal separation.

Audit records contain UTC time, event/outcome, actor/role or CLI effective UID where available, origin, validated IP for web requests, server-generated request ID, authorized resource/institution ID or attempted numeric route ID on denial, and relevant role/membership change IDs. Failed login attempts use a keyed account fingerprint rather than raw email; key rotation changes fingerprints. Logs contain personal data and must be access-restricted. Passwords, session IDs, cookies, CSRF tokens, raw request data, notes, uploaded file contents and filenames are not recorded by the audit service.

If audit insertion fails, the app logs a generic critical diagnostic, refuses new logins and protected successful reads, rolls back audited database mutations, and still invalidates logout sessions. File cleanup after failed uploads or database deletion is best-effort; orphaned private files require a separate operational process.

This is a security-focused MVP, not a tamper-proof audit service. Deploy centralized off-host append-only logging and alerting, automatic review and approved retention/archival, clock synchronization, disk-capacity monitoring and per-person operator accounts before relying on real audit material. Configure trusted proxies and database UTC time appropriately. The current automated workflow uses SQLite; exercise triggers and failure modes against your production database too.

### Phase 5: mandatory multi-factor authentication and account security

Apply migrations before serving the app. Existing users are deliberately unenrolled, and old sessions are denied. Every role must set up MFA before using business routes. There is no password-only exception, even for administrators.

Trusted operator (independently verify the person's identity and authorization before enrollment/reset):
```bash
php artisan pci-lite:account you@example.test enroll-mfa
php artisan pci-lite:account you@example.test suspend
php artisan pci-lite:account you@example.test reactivate
php artisan pci-lite:account you@example.test revoke-sessions
php artisan pci-lite:account you@example.test reset-mfa
```
Only enrollment/reset prints a randomly generated one-time activation token; deliver it through a pre-established, independently verified secure channel. Do not paste it into issue trackers, CI logs, or chat. Tokens expire in 15 minutes. Reset invalidates previous factors/recovery codes and revokes sessions. Suspension denies sign-in and later requests; reactivation does not restore previous sessions. Role changes revoke sessions too. A trusted operator must issue a new activation token if enrollment is interrupted after token consumption.

After a correct password, the browser holds a pending session for up to five minutes but is still a guest. An unenrolled user submits the activation token, manually adds the displayed Base32 setup key to an authenticator (SHA-1, six digits, 30 seconds), and confirms the current code. Eight single-use recovery codes are displayed once; save them securely. Enrolled users submit an authenticator code or recovery code after the password step. A recovery code does not satisfy recent-TOTP checks for sensitive actions.

TOTP secrets are encrypted with Laravel APP_KEY; activation/recovery values are random high-entropy values stored as hashes. Current and immediately prior TOTP steps are accepted; atomically record the last verified step to prevent reuse. Per-account MFA attempts are limited to five per five minutes across source IPs and pending sessions. A successful factor verification clears the counter. Phase 1 password limits remain. Use a cache backend with atomic increments/locks shared by every application worker. Keep clocks synchronized and avoid sharing authenticator keys.

Sensitive operations (institution/assessment/evidence deletion, evidence download/review and CSV export) require a TOTP verified within five minutes. If denied, open **Security verification**, enter your password and a fresh TOTP, then retry the operation; an old code or recovery code cannot satisfy step-up. No automatic replay of original requests. Logout remains available. Session version and active account status are rechecked with the current database user before business route binding/permissions; revocation affects subsequent requests, not work already in flight or downloaded data.

Audit events record password verification, successful/failed MFA, recovery use, enrollment, lifecycle operations, step-up and revoked sessions without factor values. Business access logs remain separate. Never use real payment data in the MVP. Protect APP_KEY and session storage, use HTTPS, configure trusted proxies, set APP_DEBUG=false and prevent response/POST-body capture in monitoring tools. TOTP is not phishing-resistant. This self-contained RFC 6238 implementation and operator reset procedures require independent review before production; consider audited MFA libraries or a managed identity provider with passkeys/WebAuthn, password recovery, unique named support operators, notification and verified reset policy. No self-service factor replacement or password reset is implemented.

```bash
php artisan test --filter=TotpTest
php artisan test --filter=AccountSecurityTest
php artisan test
```

### Phase 6: secure evidence management

Evidence is sensitive audit material. Use synthetic/redacted evidence only; never
upload PAN, CVV, PIN data, credentials or other secrets. This phase is an MVP
security control, not a claim of PCI DSS compliance.

* PDF, PNG, JPEG and UTF-8 text only, 10 MiB maximum. Server-side type, header,
  name, size and structural checks precede encrypted storage.
* New uploads are quarantined. Only a trusted operator can run a malware scan.
  No download or independent review until the scan returns clean; every read
  verifies a bounded decrypted snapshot against its recorded SHA-256 digest.
* New versions are separate files/rows linked to a predecessor, scoped to the
  same institution, assessment and control. Each requires a new scan and review.
* Administrators retire rather than delete evidence. Prior versions and audit
  records stay available as metadata. An operator may purge encrypted bytes only
  after retirement, expiry and absence of a retention hold. Delete guards prevent
  cascading deletion of evidence, assessments or institutions containing it.
* Legacy evidence is quarantined (even if previously reviewed), not retroactively
  encrypted or purged, and must be replaced by a new version.

Install and maintain ClamAV and fresh signatures outside the web app. Configure
`EVIDENCE_CLAMAV_BINARY` (default `/usr/bin/clamscan`) and
`EVIDENCE_RETENTION_DAYS` (default 365, configurable 1–3650; policy choice, not
a PCI requirement) in the deployment environment, then clear/rebuild config cache.
Existing retention dates are not changed by config edits. Run migrations after
backing up the database and evidence storage; never use migrate:fresh in production.
Use at least 256 MiB PHP memory and matching web server/PHP upload limits.

Trusted server operators (not web administrators) run these commands using the
numeric evidence ID shown in the evidence library; each asks for confirmation:

    php artisan pci-lite:evidence 42 scan
    php artisan pci-lite:evidence 42 hold
    php artisan pci-lite:evidence 42 release
    php artisan pci-lite:evidence 42 purge

Only scanner exit code 0 releases a file. A missing scanner, timeout or scan
failure stays quarantined. No production mock scanner exists. Configure and verify
real clean-file and standard antimalware test-file scans in staging before use.
Keep scanner signatures fresh, run under a least-privilege account, and protect
the operator shell. Review pending/error/blocked inventory and scan audit events.

Run `php artisan test --filter=SecureEvidenceTest` and `php artisan test`.
The feature tests use synthetic bytes and injected scanner decisions; they do not
prove the real ClamAV installation or production file permissions. Encrypt
backups, manage and rotate keys with a tested migration/recovery plan, segregate
database/file privileges, monitor disk and scanning capacity, and define a
documented retention/hold/backup disposal policy before deployment.

See [architecture](docs/ARCHITECTURE.md) for the evidence lifecycle and limitations.

### Phase 7: PCI-Lite control assessment and readiness scoring

Run the normal migrations (backup first). Migration
`2026_12_21_000000_version_assessment_framework.php` installs the original
`pci-lite-4.0.1-v1` catalog: 36 local checkpoints, three in each of the 12
PCI DSS requirement families. References are at the requirement-family level;
PL401 identifiers are **not official PCI DSS sub-requirement codes**. Consult
the [PCI SSC document library](https://www.pcisecuritystandards.org/document_library/)
for the current full standard, applicability and testing requirements. Do not
use the checklist instead of the official ROC, SAQ or assessment procedures.

New assessments automatically include all 36 checkpoints; prior demo records
and their controls remain `legacy-demo`. They retain historical demo scores,
are explicitly excluded from v1 averages, and cannot be marked completed under
the new rules. No silent migration of old decisions to the new checklist.
Create a new assessment for the v1 framework.

For every evaluated checkpoint record a rationale. Compliant and N/A need
at least one independently reviewed, clean, active evidence version mapped to
the same assessment and checkpoint. A gap needs an action, owner and due date.
An unsupported decision is effectively unassessed. Evidence retirement, purge
or scan/integrity failure can reopen a decision without erasing its reported status.
Results use revision checks to prevent stale forms overwriting a newer submission.
Completion requires documented scope, all decisions resolved and at least one
applicable checkpoint; completion is not certification and may contain gaps.

Readiness = floor(100 × (compliant + 0.5 × partial) / (all checkpoints − substantiated N/A)).
Unassessed and missing rows count as zero. Coverage = assessed decisions
(including substantiated N/A) / all checkpoints. All-N/A readiness is unavailable.
The UI and CSV distinguish reported/effective statuses, show coverage and
requirement-level breakdowns, and list remediation actions and overdue work.
The average is an unweighted mean of available v1 assessment scores, not an
institution certification score. Legacy records are not mixed in.

Run `php artisan test --filter=ControlAssessmentEngineTest` and the full suite
after deploying to a disposable test environment. Real scanner and production
database tests are still needed. Use synthetic/redacted documents only.

### Phase 8: remediation management and risk tracking

The normal migration creates a remediation register from existing v1
partial/non-compliant results and imports former plans without inventing
assignees or risk ratings. Newly recorded v1 gaps create one persistent task
per assessment/checkpoint automatically. Legacy demo results are excluded.
Ordinary assessment completion remains distinct from remediation closure.

Open **Risk & remediation** to see institution-scoped tasks, filter by risk,
state, overdue status or assignment, and inspect history. An administrator
selects an active eligible institution member (admin or assessor), a
corrective action, due date, and reasoned likelihood and impact (1–5 each).
Risk = likelihood × impact: 1–4 Low, 5–11 Medium, 12–19 High, 20–25 Critical.
Unknown ratings remain Unclassified, not Low. This is an internal
prioritization policy, not an official PCI DSS risk score or required TRA.
See PCI SSC guidance:
https://blog.pcisecuritystandards.org/just-published-pci-dss-v4-x-targeted-risk-analysis-guidance

The assigned worker starts work, uploads a new evidence version for the
checkpoint, obtains a clean malware scan and independent evidence review
(Phase 6), then submits it with a retest summary. A separate reviewer or
administrator verifies the exact linked evidence and rationale, approves or
returns work for revision. An approval updates the assessment result to
Compliant in the same transaction. No direct assessment form bypass is
allowed for tracked gaps. If closure evidence loses eligibility, the task
shows Needs reassessment and the score loses credit; an administrator
reopens a new cycle. A newly recorded gap also reopens a previously closed
task. Old events remain visible. All dedicated task mutations require recent
TOTP verification and a matching revision. Assessment-driven automatic task
creation/reopening follows the existing assessment-write session policy.

Run `php artisan test --filter=RemediationWorkflowTest` plus the full suite
after migrating a disposable database. Back up before migrating; the rollback
refuses to discard task history. Use synthetic/redacted evidence and avoid
secrets in task notes. No external notifications, arbitrary enterprise risks,
formal risk acceptance, official targeted risk analysis or residual risk
rating are included. The register covers recorded v1 assessment gaps only.

### Phase 9 reporting and analytics

Open **Reporting & analytics** from the sidebar and choose an assigned institution.
See readiness, coverage, the latest v1 assessment's requirement breakdown, control
decisions, active/overdue risks, evidence review status, and the latest 24 v1
assessments' currently recalculated scores. Historical comparisons are not frozen
snapshots. Legacy and other framework versions are excluded.

Administrators and reviewers can use **Export readiness CSV** or **Print / save
executive PDF** after recent security verification. Print from your browser and
select Save as PDF; the app does not generate a server-side binary PDF. Export
results are sensitive, and must be handled according to your institution's policy.
The original individual assessment report/CSV remains available.

Run `php artisan test --filter=ReportingAnalyticsTest` then `php artisan test`.

### Phase 10 compliance monitoring

Open **Compliance monitoring** and select an assigned institution. Daily alert
reconciliation checks evidence freshness, retention review deadlines, the current
effective assessment state, reassessment schedules and active remediation risk.
The dashboard shows the last successful scan and warns when it is missing,
stale or a failed attempt was recorded. These are internal policy reminders,
not certification or automated security scanning. No evidence is purged and no
assessment decision is changed by this command.

Run as an authorized server operator:

```sh
php artisan migrate
php artisan pci-lite:monitor
php artisan schedule:list
php artisan test --filter=ComplianceMonitoringTest
php artisan test
```

The schedule is daily at 01:00 UTC (03:00 Zimbabwe time); deployment must actually
configure the host scheduler. In-app alerts are the only notification channel
in this MVP; no email or SMS is sent. See architecture documentation for default
intervals, failure handling and production requirements.

### Phase 11 access administration and My account

Administrators can select an assigned institution in **Access administration**,
search/filter its roster, and submit grant/revoke/role-change requests after
recent security verification. The request does not modify access until an
authorized server operator independently verifies and approves it. Global
administrator roles and multi-institution role changes are not delegated to
tenant admins.

Run the migration and review pending access requests as a trusted operator:

```sh
php artisan migrate
php artisan pci-lite:access-requests
php artisan pci-lite:access-request 1 approve
# Or: php artisan pci-lite:access-request 1 reject
php artisan test --filter=SecureAdministrationTest
php artisan test
```

Replace 1 with the reviewed request ID. Approval is interactive and requires
verification of the requester/target and organizational authorization. A grant
to an unprovisioned account stays pending; use the existing create-user and
MFA enrollment operator procedures before approval. Apply only the approved
role/membership changes. No public registration or new web MFA-reset endpoint.

All verified users can open **My account** to change their display name and
password (current password and recent MFA required). Password changes sign out
existing sessions and require fresh login. Browser accessibility and production
concurrency testing remain deployment work.

# PCI-Lite architecture

## MVP structure

```text
Browser
  └── Blade views and HTML forms
        └── Laravel web routes
              ├── Controllers: validation and use-case coordination
              ├── Eloquent models: institutions, controls, assessments, results, evidence
              ├── ComplianceScoringService: shared score and gap calculation
              └── SQLite locally / MySQL-compatible database in deployment
```

Blade keeps the first version simple: form submissions use Laravel's normal CSRF protection and server-side validation, with no separate frontend build required. Eloquent and migrations keep the data model portable between SQLite and MySQL. Score calculation lives in one service so the dashboard and reports cannot drift to separate formulas.

## Data relationships

- Users and institutions have a many-to-many membership relationship via the institution_user table, with a unique composite key and cascading foreign keys.
- An institution has many assessments.
- An assessment has one result for each applicable PCI-Lite control and may have many evidence records.
- A result belongs to one PCI-Lite control.
- Evidence belongs to an assessment and may be linked to one control.

The seeded controls are illustrative demo records. Before relying on the app for an actual assessment, replace them with control statements from the PCI DSS version and validation programme applicable to the organisation.

## Score definition

For this MVP, each applicable assessed control contributes 1 point when compliant, 0.5 when partially compliant, and 0 when non-compliant. The percentage is earned points divided by the number of applicable assessed controls. Not applicable and not assessed controls are excluded. If there are no applicable assessed controls, the score is 0%. This is a progress indicator only, not a PCI DSS validation result.

## Before production

Phase 1 adds session-based login and route authentication. Phase 2 adds role-based authorisation. Phase 3 adds institution-level access boundaries in the application. Phase 5 adds required MFA, account disablement and session revocation. Before production, add secure password recovery, phishing-resistant MFA and operational verification; protect uploaded files behind authorised routes and private object storage; add audit events and retention policies; configure backups, TLS, monitoring and secrets; test file upload/scan procedures; and review implementation against the organisation's applicable PCI DSS validation requirements. Never store sensitive authentication data or unmasked cardholder data in this app.

## Phase 1 authentication

Guest requests to business routes are redirected to GET /login (JSON requests receive 401). In Phase 1 POST /login validated input and used the web session guard to retrieve the user and verify the password hash; Phase 5 replaces guard login with a password-only pending challenge and establishes the guard only after MFA. The controller normalizes email, rate-limits login attempts by source and account, and rotates the session identifier on successful password and MFA steps. Protected requests restore the user's identity from the server-side session. POST /logout invalidates that session and regenerates its CSRF token. The guest login routes and public health endpoint are the intentional public surface; the root redirects to the protected dashboard.

There is no public account registration. A trusted operator provisions a named account using the interactive artisan command; the existing User model hashes the password. Phase 2 enforces global role permissions on business routes; Phase 3 additionally checks institution membership.

## Phase 2 authorization

The role and permission enums define an allowlist. AppServiceProvider registers each permission as a Laravel gate; each business route requires auth and can:workspace.view, with an additional permission for writes, deletes, downloads and reports. A denied gate returns 403 before the controller runs. The Blade @can checks hide unavailable actions and render assessment results read-only, but are not the security boundary.

User.role defaults to viewer at the database and model layers and is not mass assignable. Role provisioning and changes are trusted server CLI operations only. Invalid role values deny access. Global roles do not imply institution membership.

Evidence upload assigns uploaded_by from the authenticated account and prohibits client-supplied review state. Review is a separate POST under a role-and-record gate, with an atomic conditional database update recording reviewer and timestamp. Self-review, legacy evidence without uploader attribution, repeated review and missing files are rejected. Reviewer and administrator can download via authenticated private-disk access. Role permissions alone do not establish tenant isolation or content safety scanning; legacy storage and orphan cleanup remain operational concerns. Production audit logging, revocation, and scope review remain pending.

## Phase 3 institution isolation

```text
Authenticated request (current user)
  ├── Object URL: explicit model binding checks visibleTo(user)
  │     └── Missing or foreign institution/assessment/evidence -> 404
  ├── Role gates check action permission -> 403 if denied
  └── Controller
        ├── Collection: visibleTo(user) before pagination/aggregation
        ├── Create/upload: resolve submitted parent with visibleTo(user)
        └── Bound object: operate on its existing ownership chain
```

Institution is the tenant boundary. Assessment inherits the institution through its foreign key; evidence and assessment results inherit it through their parent assessment. `Institution::visibleTo` restricts the query to institutions whose membership relation includes the authenticated user. Assessment and Evidence scopes traverse their parents. The shared control catalogue is global and contains no institution-specific results. Laravel's explicit bindings in AppServiceProvider cover every existing object route; checks are server-side rather than dependent on hidden UI controls. Collection queries are explicitly scoped, including form selectors and dashboard metrics. Reports use the bound assessment and private downloads use the bound evidence. Successful workspace responses use private/no-store caching; the generic private local-disk serving route is disabled.

Creation validates the submitted parent ID against membership before any side effect. Assessment ownership is fixed, even for members of both institutions. Evidence review also checks membership in its conditional update. Role gates remain unchanged in purpose, and self-review remains forbidden.

Existing records receive no membership backfill. A trusted console operator can list institution IDs and grant/revoke memberships, and new institution creation atomically grants only its creator. The database pivot enforces uniqueness and referential integrity, not access policy. The user's role remains global across their memberships; there is no web-based membership management. Membership is queried from the database on each applicable request instead of relying on a session-stored institution list. Revocation applies to later requests but cannot recall downloads or guarantee cancellation of already-running requests.

Future routes, jobs, exports and queries must explicitly preserve this ownership chain. There is no database row-level security, per-institution role assignment, dedicated tenant storage partition or membership audit trail yet. Test against the intended deployment database, reverse proxy, storage layout and concurrent grant/revoke scenarios before production.

## Phase 4 security audit trail

- `SecurityAuditLog` accepts fixed typed fields and inserts into `security_audit_logs`. The migration rejects unsupported drivers and installs database triggers that prevent row updates and deletes, plus existing-ID replacement on SQLite. No FK cascade can erase historical records when a user or institution is deleted.
- `AuditWorkspaceAccess` is a global middleware wrapper around the route pipeline, not a gate inside a protected route. It logs successful safe-method reads (including lists, reports and evidence download preparation), guest redirects/401, role denials/403, missing-or-hidden/404, CSRF rejection/419, validation failures, conflict and selected internal errors on named business/auth routes. No unscoped tenant lookup on a denied route. It deliberately ignores unmatched URLs and health checks.
- The authentication controller logs rejected login submissions (including lockouts and lock timeouts) and successful login/logout once, capturing the logout actor before session invalidation. A failure fingerprint is HMAC-SHA256 keyed by APP_KEY, not a plaintext email; rotate keys according to policy. Pre-controller auth denials have route-name events. The application does not copy credentials or raw headers.
- All ten existing mutation endpoints log actor, resource, institution and action inside the database transaction. Results are logged as a batch event, not each note or changed field. Institution creation includes its automatic membership creation in the event. File uploads compensate for failed DB writes; evidence deletion removes the file after DB commit. A crash or file deletion failure may leave an inaccessible orphan. Cascaded business-record deletes have a parent event rather than per-child events.
- CLI user provisioning, role updates, membership grants/revokes, institution listing and audit reading are logged. Repeated grant/revoke and role assignments are recorded as successful confirmed commands even if state did not change. Cancelled/invalid operations record safe generic reasons. CLI actor is server operator (effective UID when available), not an authenticated web user; individual identity needs unique OS accounts.
- A failed insert raises a generic HTTP 503 after emitting a fixed critical diagnostic; transactional state rolls back, read responses are withheld, new sessions are invalidated, and logout still invalidates the session. Failure reporting itself needs operational monitoring. If a process crashes between committing a log and sending the response, the log represents the authorized action/response preparation, not proof of receipt.

This phase provides application-level append-only controls, not cryptographic proof, immutable storage, or database-owner protection. The trusted operator can read global records; no web endpoint exists for audit logs, avoiding institution information exposure. Require separate migration/runtime principals in MySQL, central copying to a restricted immutable log sink, automatic daily security review, alerts on log failure and alteration, appropriate retention and synchronized clocks. SQLite-only CI does not prove MySQL behavior. Access logs for reverse proxy, OS, direct SQL, unmatched routes, health checks and background jobs must be provided separately. Logs are sensitive even without raw secrets. The audit trail does not establish PCI DSS certification.

## Phase 5: Account security and MFA

Password authentication now verifies the hash without logging in the session guard. A server-controlled pending record contains account ID, version and issue time, expires after five minutes, and is checked against the current account. Initial setup requires a separate operator-issued 256-bit one-time activation token (15-minute validity; hash stored, CAS consumption); then displays a random 160-bit Base32 seed from an encrypted pending-session value. A correct TOTP persists its encrypted seed and last accepted step and creates eight independent 128-bit random recovery codes; only hashes persist. Codes appear in a private/no-store response, not a query parameter or flashed input. The application logs in only after the factor and security audit transaction succeed. Session IDs rotate at password, final login and step-up boundaries.

Totp implements RFC 6238 (HMAC-SHA1, six digits, 30 seconds, current/previous step). PHP HMAC and random_bytes are used, not external services. The unit test exercises six public RFC Appendix B SHA-1 vectors (8-digit reference outputs) and six-digit window/replay logic. MfaFactors uses a conditional update of last_step and account version, and a transactional delete of one recovery hash under a row lock; use the production database/cache and concurrency tests before relying on this MVP. Audit insertion failure rolls back factor consumption. Key rotation requires retaining old encryption keys or supervised reenrollment. No secret, activation code or recovery code goes to audit log. Laravel exception configuration excludes factor inputs from flashed state.

The EnsureVerifiedSession middleware requires fresh account status, enrolled factor, and matching browser session account ID and auth_version; it runs after authentication and before SubstituteBindings so stale sessions cannot access foreign objects. Existing role and membership authorization remains. RequireRecentFactor checks a five-minute most-recent TOTP timestamp for sensitive routes. Step-up requires password and a new TOTP, never recovery. Recovery login can use normal scoped workspace access but cannot perform step-up-protected actions without TOTP. Operator lifecycle changes and role changes increment auth_version; this is logical revocation rather than physical removal of all stored session rows. The preexisting idle-session policy remains.

Trusted CLI account commands are confirmed and audited; operators must verify identity independently and deliver activation credentials securely, with named OS accounts. No public reset, no password-only bypass, no automatic or self-service factor replacement, no phishing resistance. Pending sessions and sensitive responses are protected by HTTPS, secure cookies and no-store; direct users to a genuine app origin. Central logging, verified clock synchronization, production database and shared cache behavior, server/proxy secret handling, phishing-resistant alternatives, password recovery, enrollment delivery and breach notification procedures need separate review.

## Phase 6 — Secure evidence lifecycle

```mermaid
flowchart TD
    A[Verified session + upload permission] --> B[Institution-scoped assessment and predecessor]
    B --> C[Filename, size, extension, MIME and signature checks]
    C --> D[SHA-256 + authenticated encryption + private storage]
    D --> E[Pending row + audit event]
    E --> F[Trusted CLI: verify bytes and scan with ClamAV]
    F -->|clean| G[Clean]
    F -->|blocked or error| H[Quarantine]
    G --> I[Scoped download permission + fresh MFA + integrity check]
    G --> J[Independent reviewer + fresh MFA + integrity check]
    E --> K[Admin retirement + audit]
    H --> K
    G --> K
    K --> L{Retention expired and no hold?}
    L -->|No| M[Retain ciphertext and metadata]
    L -->|Yes| N[CLI audit purge intent, remove bytes, audit completion]
    N --> O[Preserve metadata and version history]
```

**Trust boundaries.** Route bindings, permissions, and recent TOTP checks from
Phases 2–5 remain in place. The client cannot set security metadata. The
server's local private filesystem stores authenticated encrypted bytes with
random generated names. SHA-256 detects mismatch with the database record;
Laravel Crypt authenticates ciphertext using APP_KEY, which must be protected.
The digest is not a digital signature and does not prove document truth or
protect against a privileged actor able to replace both bytes and metadata.
The scanner sees a plaintext in-memory snapshot on stdin, not an untrusted
path or command. Scan, review, download and deletion intentions are audited
without filenames, hashes, file bodies or operational exception dumps.

**Retention and concurrency.** A predecessor may have at most one successor
(database unique constraint); new versions cannot move assessment/control.
Old versions remain available while clean and active. The application never
deletes evidence rows and SQLite/MySQL/MariaDB triggers guard against parent
cascade deletion. This is not WORM storage: a database/filesystem owner can
alter data, drop triggers, or replace keys. Purge records durable intent before
deletion, then rechecks eligibility while locked and records completion. If
file deletion succeeds but completion fails, operator retry reconciles the
intent; absence of bytes does not prove media or backup erasure. Retention holds
block purge; retention expiry alone does not imply purge. Legacy files remain
in existing private storage with no automatic deletion policy; plan an audited
migration before real deployment. Database/filesystem IO is not globally atomic;
monitor orphaned ciphertext, failed purge intent, and storage capacity.

**Security limitations.** File identification is not complete parsing or content
disarm; PDF may contain active content. Attachment-only delivery plus antivirus
reduces, not eliminates, risk. No DLP/cardholder data detection, quotas,
automatic scan scheduling, scanner signature freshness enforcement, content
disarm, centralized secure object storage, cryptographic signing, or automatic
backup erasure in this phase. A scan may take up to 90 seconds and holds the row
lock; pre-existing in-flight reads cannot be revoked retroactively. SQLite
tests do not establish MySQL/MariaDB concurrency or deployment behavior.
Deploy with a managed key store, encrypted backups, separate scanner isolation,
rate limits, resource quotas, out-of-band logging, approved retention policy,
and tested restoration. Always use synthetic/redacted documents in the MVP.

## Phase 7 — Versioned control assessment engine

### Scope, design and provenance
The frozen `App\Compliance\PciLiteFrameworkV1` catalog defines 36 original,
simplified internal checkpoints (3 for each PCI DSS requirement family) with
local IDs, assessment prompts and recommendations. It maps broadly to PCI DSS
v4.0.1, published June 2024. Official source:
https://blog.pcisecuritystandards.org/just-published-pci-dss-v4-0-1
and https://www.pcisecuritystandards.org/document_library/ .
PCI SSC explains that non-applicability must be verified and documented:
https://www.pcisecuritystandards.org/faqs/do-all-pci-dss-requirements-apply-to-every-system-component/ .
This catalog is not exhaustive, is not official PCI SSC requirement text, and
does not replace applicability analysis, testing, SAQs, ROCs, or an assessor.
New versions must use new IDs and retain old definitions; migration adds the
new catalog without changing old rows, and a runtime comparison detects v1
catalog drift. Historical legacy demo data is non-comparable and not certified.

```mermaid
flowchart TD
    A[Scoped assessment creation] --> B[Freeze v1 catalog version and initialize 36 results]
    B --> C[Assessor reports status, rationale, gap plan]
    C --> D{Compliant or N/A?}
    D -->|Yes| E[Require linked clean active independently reviewed evidence]
    D -->|No| F[Require action owner and date for gaps]
    E --> G[Validate batch and revision; transactional save and audit]
    F --> G
    G --> H[Derive effective statuses from current evidence and metadata]
    H --> I[Requirement breakdown, readiness, coverage]
    H --> J[Remediation and reassessment queue]
    H --> K[Completion only with documented scope and fully resolved decisions]
```

### Scoring and effective status
Equal local checkpoint weights: compliant 1, partial 0.5, non-compliant and
unassessed 0. Only substantiated N/A is removed from the denominator. Missing
result rows are unassessed, and a changed/incomplete catalog suppresses the
score. No score when all are N/A. Floor integer percentages to avoid rounding
an incomplete result to 100. Coverage counts resolved decisions, including
substantiated N/A. Example: 12 compliant, 6 partial, 4 non-compliant,
10 unassessed, 4 substantiated N/A gives floor(100 × 15 / 32) = 46 readiness
and floor(100 × 26 / 36) = 72 coverage.

Evidence eligibility uses Phase 6 database metadata, including an attributed
independent review and clean active version; a general assessment file does
not count for a checkpoint. This is not a content relevance judgment by
software. Evidence binary integrity is checked by Phase 6 during download,
review and scan; scoring does not reread every encrypted file. A file changed
externally may not be detected until a vault operation updates its metadata.
Old clean active evidence can still count while a new version is pending.
Evidence may be withdrawn after completion; the UI derives Needs reassessment
from current decisions rather than silently rewriting historical status.
Partial credit is a documented self-assessment, not independent verification.
N/A must not be used to evade applicable official requirements.

### Security and operational limits
Existing auth, institution binding, RBAC, MFA and audit middleware remain.
New assessment results use server-assigned actor/time, atomic validation and
a stale form revision check. Audit logging records the batch event with
resource ID, not notes or document content. CSV export prefixes formula-like
cells with an apostrophe and uses explicit CSV escaping. Legacy reports remain
accessible only to existing authorized users. The dashboard mixes neither
legacy scores nor inaccessible assessments into the v1 average.
Completion is a workflow marker, not an attestation. No formal checkpoint
sign-off role, immutable per-decision history, risk-weighted scoring, official
SAQ/ROC generation, SLA notifications, or user-assigned remediation workflow
in this phase. Owner is a descriptive label, not an access grant. Testing
actual MySQL/MariaDB concurrency, deployed UI, ClamAV and secure key/storage
configuration remains necessary.

## Phase 8 — Remediation lifecycle and risk register

### Flow and invariants

```mermaid
flowchart TD
    A[Phase 7 partial or non-compliant decision] --> B[Open unassigned task / risk unclassified]
    B --> C[Admin assigns eligible member and classifies risk]
    C --> D[Assigned worker starts]
    D --> E[Fresh checkpoint evidence: upload scan and independent review]
    E --> F[Submit exact evidence and retest summary]
    F --> G{Independent verifier reviews and checks hash}
    G -->|Reject| D
    G -->|Approve| H[Closed + assessment compliant in one transaction]
    H -->|Evidence invalid or new gap| I[Needs reassessment / new cycle]
    I --> B
```

* One task per assessment/control, unique constraint. Imported v1 gap plans
  remain unassigned/unclassified; new gaps create tasks and audit events in
  the same transaction as the assessment update.
* Risk factors use ordinal 1–5 inputs with written rationale: likelihood ranges
  from rare to almost certain; impact ranges from negligible to severe. Product
  bands 1–4 Low, 5–11 Medium, 12–19 High, 20–25 Critical are a local MVP policy,
  not a mathematical probability/loss estimate or a PCI SSC rating. Deadline
  and unknown-risk visibility help triage. Risk ranking does not change Phase 7
  equal-weight readiness calculation or permit disregarding a requirement.
  PCI SSC targeted risk analyses cover specific frequency and customized
  approach use cases; this simple register cannot replace them. See:
  https://blog.pcisecuritystandards.org/just-published-pci-dss-v4-x-targeted-risk-analysis-guidance
* New RBAC permissions are explicit. Administrator manages classification,
  assignment and reopening; admin/assessor work only on assigned tasks;
  reviewer/admin verify; all workspace roles see only member institutions.
  Task route binding prevents IDOR, and fresh TOTP gates dedicated writes.
* Task and assessment revisions prevent stale forms. Lock acquisition for
  mutation is parent assessment, task, result/evidence. An assignee is checked
  against active non-suspended institutional members when assigned and against
  current RBAC and membership when acting. Name label is historical, not a grant.
* Submit and approve require matching assessment and checkpoint, new evidence
  (ID watermark and timestamps in the current cycle), independent reviewed
  clean active metadata, and verified bytes via EvidenceVault. Approval also
  pins SHA-256 and refuses a different digest. The creator, current or earlier
  cycle assignee, submitter, cycle reopen actor and evidence uploader cannot
  approve closure. A rejection preserves the journal and requires resubmission;
  the same eligible evidence can be resubmitted if additional retesting is
  documented. Reviewers must judge actual content/retest sufficiency.
* An authorized independent closure updates task, result attribution/notes,
  assessment revision and audit events atomically. Direct assessment edits may
  not mark a tracked active gap Compliant/N/A or erase it. A new gap after
  closure opens a fresh cycle. Risk rating never authorizes bypass or acceptance.
  A closed task whose pinned evidence becomes unavailable displays Needs
  reassessment; the effective result becomes Not assessed instead of silently
  receiving credit from another document. Admin must reopen to resume work.
* Remediation event history is append-only via database triggers and retained
  through restricted foreign keys and parent guards. Journal snapshots actor,
  status, risk factors, assignment, plan, evidence ID and note; the Phase 4
  security audit event records IDs and event type only (not user text).
  Audit failure rolls back task changes. Database owner can still alter triggers,
  and there is no external immutable retention backend.

### Limits

Only v1 control gaps, not arbitrary enterprise risk events, are in the register.
No risk acceptance/exception workflow, email reminders, SLA automation, formal
TRA, or evidence freshness policy beyond the cycle watermark. A worker may
be assigned before MFA enrollment but cannot access the app until verification.
The role/membership checks are not distributed across simultaneous privileged
membership changes; production database/concurrency tests remain necessary.
Readiness derives closed evidence validity from metadata, not re-reading bytes
on every page (the vault verifies bytes on submission and verification).
In-flight downloads cannot be revoked retroactively. The register reads
visible tasks before filtering/pagination; optimize for large portfolios later.
No formal institution-wide sign-off/certification.

## Phase 9 — Reporting and analytics

- `GET /reports/analytics` lists only institutions assigned to the authenticated,
  MFA-verified user. `GET /reports/analytics/{institution}` uses the existing
  institution route binding and rechecks membership inside ReportingAnalytics.
- Reports reuse ComplianceScoringService's effective (not merely reported)
  statuses. The newest v1 assessment is selected by assessment date, then ID.
  A newer legacy assessment does not supersede it. Invalid catalog rows expose
  no readiness/coverage/gap counts. An empty report is not 100% compliant.
- Readiness comparison is limited to the newest 24 v1 assessments within the
  selected institution; display order is oldest to newest. This recalculates
  scores with current evidence and remediation state: it is NOT an immutable
  time series, an audit snapshot or proof of improvement at a past date.
  No cross-institution pooled readiness score is introduced.
- Risk and evidence metrics refer only to the latest selected v1 assessment.
  The risk register counts effective closure state, including reopened needs
  reassessment; an overdue task is due before today and effectively not closed.
  Critical/high are internal risk levels; unclassified is not treated as low.
  Evidence counts separate clean independently reviewed, clean awaiting review,
  unavailable/not eligible and retired/purged. Unlinked evidence is included in
  these metadata counts but never grants control-specific readiness credit.
- `GET /reports/analytics/{institution}/csv` produces a bounded readiness
  comparison CSV (metadata only); cells are neutralized against spreadsheet formula
  injection, numeric IDs are used for filenames, no raw evidence or file paths.
  Existing assessment-detail CSV remains unchanged.
- `GET /reports/analytics/{institution}/print` serves an executive print layout.
  Browser Print / Save as PDF produces the PDF. No PDF library or external service
  is required. Both export endpoints require reports.export and recent TOTP via
  the existing middleware; the global audit wrapper records reads and denials
  with institution IDs, and fails closed on audit write failure. Responses are
  private/no-store. This is endpoint authorization, not DRM or copying prevention.
- No migrations, new packages, new runtime secrets or new permissions are needed.
  Print fidelity in multiple browsers, production DB load testing, immutable
  historical snapshots, and deployment hardening are deferred.

```mermaid
flowchart TD
    A[Verified workspace user] --> B[Scoped institution route binding]
    B --> C[ReportingAnalytics: recheck membership]
    C --> D[Latest 24 v1 assessments]
    D --> E[Existing scoring service]
    C --> F[Latest assessment risk and evidence metadata]
    E --> G[Institution analytics view]
    F --> G
    B --> H[Export permission + recent TOTP]
    H --> C
    E --> I[CSV comparison or print-ready executive report]
    F --> I
    I --> J[Audit record before response]
```

## Phase 10 — Compliance automation and continuous monitoring

The trusted server operator can run `php artisan pci-lite:monitor`. Laravel's
scheduler registers this command daily at 01:00 UTC (03:00 Zimbabwe time),
with a 60-minute non-overlap lock. This is a daily metadata reconciliation,
not live monitoring of payment traffic or a full vulnerability scanner.

```mermaid
flowchart TD
    A[Server scheduler or trusted operator] --> B[ComplianceMonitor]
    B --> C[Lock institution and begin transaction]
    C --> D[Existing scoring engine]
    C --> E[Evidence review and retention dates]
    C --> F[Effective remediation state and risk]
    D --> G[Raise/update alerts by unique condition and source]
    E --> G
    F --> G
    G --> H[Resolve conditions absent from successful scan]
    H --> I[Audit and successful heartbeat commit]
    I --> J[Membership-scoped monitoring dashboard]
```

### Internal policy parameters

`config/monitoring.php` defines a 180-day evidence freshness review interval,
a 365-day institution reassessment interval, a 30-day advance warning window
and a 36-hour stale-monitor threshold. These are MVP policy choices, not
assertions of PCI DSS prescribed intervals. Change them to approved policy
before deployment and rerun configuration cache when applicable.

- Reassessment is based on the newest non-future v1 record marked Completed
  that is effectively complete. If the newest such record is no longer
  effectively complete, or none exists, flag missing/invalid completion rather
  than assuming a prior score or allowing a draft to postpone reassessment.
- Compare prior reported Compliant/Not applicable decisions with effective
  scores for all v1 assessments; flag loss of validity and invalid catalogs.
  Effective state counts use the existing Phase 7/8 rules. No scoring formula
  changes or automatic decision changes are made.
- Evidence age uses independent review timestamp. Due review is a follow-up
  alert, not an automatic withdrawal of credit. Unavailable or unreviewed
  active evidence is flagged using metadata. Retention review is distinct
  from freshness: it never grants permission to delete. Legal/retention hold
  suppresses retention reminders, and retired/purged evidence does not generate
  freshness alerts. Actual file integrity verification remains Phase 6 behavior.
- All active remediation, including earlier assessments, is monitored.
  High/Critical risks escalate even before their deadline; overdue means due
  date strictly before today UTC. Invalid closure is flagged independently.
- Unique (institution, condition, source type, source ID) keys prevent duplicate
  reminders. Recurrence reopens the same alert; its first-seen timestamp resets
  for the new episode. Fixed-code audit events record raising, change, reopening,
  resolution and execution. A condition can resolve only after a successful
  complete scan of that institution. No manual dismiss endpoint is exposed.
- Heartbeats and alerts commit with the audit event. A failure rolls back that
  institution's reconciliation; other institutions continue. If auditing is
  available a failed-attempt marker is recorded separately. If audit/database
  are unavailable, the last success remains unchanged and becomes stale,
  and the command exits non-zero. Monitor server logs/exit codes externally.
- `GET /reports/monitoring/{institution?}` inherits verified-session, workspace
  role, no-store and audit middleware. The institution binder and controller
  enforce membership. Alerts are paginated, severity ordered and contain
  fixed condition codes and numeric resource IDs only. Source names, secrets,
  files or arbitrary notes are not copied into alert rows.

### Deployment considerations

Run `php artisan migrate`, then `php artisan pci-lite:monitor` once and inspect
the UI and audit logs. Configure the host cron to run Laravel's scheduler each
minute, e.g. (replace path and run under the restricted application account):

```cron
* * * * * cd /path/to/pci-lite && php artisan schedule:run
```

Keep cron logs protected and collect nonzero exit/failure events through
operational monitoring. Use one scheduler host or shared production cache and
verify lock behavior. Database row locking serializes scans on MySQL/MariaDB;
SQLite write contention can fail safely and require retry. Alerts are eventually
consistent as source workflows may run concurrently. No email/SMS, jobs that
touch evidence bytes, browser notification permissions or external providers are
introduced. Production scheduling, database concurrency/load and recovery need
deployment validation.

## Phase 11 — Secure administration and user experience

### Authority boundaries

The app's roles remain global and memberships institution-specific. The new
`access.request` permission is granted exclusively to administrators. It permits
reading member metadata and submitting a request, not changing access. Existing
institution creation still attaches only its creating administrator.

- `GET /administration/access/{institution?}` lists the actor's own institutions,
  and the selected institution's members and request history. Member and request
  lists are paginated separately; member search/role and request-status filters
  remain within the tenant scope. The query selects name, email, role,
  suspension status and a computed enrollment boolean, never credential hashes,
  MFA secrets, recovery codes, or activation tokens.
- `POST /administration/access/{institution}` requires verified MFA session,
  access.request, recent TOTP, CSRF and request throttling. The service rechecks
  membership, administrator role, suspension, and authentication version in
  its transaction. Grant requests record a normalized email without looking up
  whether a global account exists. Revoke and role_change requests resolve the
  target only through the selected institution's members. Self-management,
  targeting another administrator and requesting administrator role are denied.
  Unique pending keys deduplicate the same action/target/institution.
- The trusted operating-system operator explicitly reviews and approves/rejects
  pending requests. No web approval route exists. Approval rechecks requester
  identity, recent security-version changes, current role and membership; the
  target ID and current role must match the operator preview. A grant needs an
  existing, non-suspended, non-administrator account. Revoke affects only that
  institution. Global role changes are allowed through this request workflow
  only for non-admin members belonging exclusively to the requesting institution.
  Multi-institution role changes and administrator management remain separate
  global operations using existing trusted CLI controls. Operator must verify
  organizational authorization and identity outside the app before confirmation.
- All approved changes bump the target's auth_version and therefore revoke
  existing authenticated sessions and pending MFA sessions. Audit event, access
  update and request state commit atomically. No plaintext credentials are stored
  in the request or audit log. Submitted email is PII within the protected tenant
  request record; retention must follow approved organizational policy.
  Pending requests cease to be eligible after requester's auth_version changes.
- `pci-lite:access-requests` lists a bounded pending queue to trusted operators.
  `pci-lite:access-request ID approve|reject` displays the request and current
  role, then requires interactive confirmation. Existing create-user/account
  commands remain responsible for secure provisioning and one-time MFA setup;
  no activation token or password is displayed in this web UI.

```mermaid
flowchart TD
    A[Institution administrator] --> B[Scoped roster + recent MFA]
    B --> C[Submit access request]
    C --> D[Pending request and audit record]
    D --> E[Trusted operator verifies authority and identity]
    E --> F{Approve?}
    F -->|No| G[Reject and audit]
    F -->|Yes| H[Recheck requester and target]
    H --> I[Apply membership or restricted role update]
    I --> J[Increment authentication version]
    J --> K[Commit request and audit together]
```

### Self-service account

All verified workspace users can open /account, view their own profile and
memberships and edit display name only. Password changes require recent TOTP,
current password verification, the existing 12-character letters-and-numbers
policy and 72-byte maximum, and a rate limit. Passwords use the existing hashed
cast, are never reflected or flashed; the transaction increments auth_version,
clears the remember token and audits the change. The current session is then
invalidated and the user signs in again with MFA. Other users' passwords,
email, roles, MFA factors and suspension state cannot be edited here.

### Interface and operational limitations

The navigation is grouped by workspace/account, includes role-aware admin
actions, and features quick links, keyboard focus, skip link, labeled controls,
responsive forms and scrollable new tables. Formal accessibility and browser
testing remain pending. No external email delivery or password reset/MFA
administration from the web is introduced. The service uses row locks and
transactional audit on approval; production concurrency, email identity proof,
operator separation of duties, protected audit retention and shared rate-limit
cache still require deployment validation. The old CLI membership command also
locks the target user row to coordinate with global-role approval.

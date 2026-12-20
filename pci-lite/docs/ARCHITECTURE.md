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

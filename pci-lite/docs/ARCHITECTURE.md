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

- An institution has many assessments.
- An assessment has one result for each applicable PCI-Lite control and may have many evidence records.
- A result belongs to one PCI-Lite control.
- Evidence belongs to an assessment and may be linked to one control.

The seeded controls are illustrative demo records. Before relying on the app for an actual assessment, replace them with control statements from the PCI DSS version and validation programme applicable to the organisation.

## Score definition

For this MVP, each applicable assessed control contributes 1 point when compliant, 0.5 when partially compliant, and 0 when non-compliant. The percentage is earned points divided by the number of applicable assessed controls. Not applicable and not assessed controls are excluded. If there are no applicable assessed controls, the score is 0%. This is a progress indicator only, not a PCI DSS validation result.

## Before production

Phase 1 adds session-based login and route authentication. Phase 2 adds role-based authorisation. Before production, add institution-level access boundaries, MFA, secure password recovery, account disablement and session revocation; protect uploaded files behind authorised routes and private object storage; add audit events and retention policies; configure backups, TLS, monitoring and secrets; test file upload/scan procedures; and review implementation against the organisation's applicable PCI DSS validation requirements. Never store sensitive authentication data or unmasked cardholder data in this app.

## Phase 1 authentication

Guest requests to business routes are redirected to GET /login (JSON requests receive 401). POST /login validates input and uses the web session guard to retrieve the user and verify the password hash. The controller normalizes email, rate-limits login attempts by source and account, and rotates the session identifier on success. Protected requests restore the user's identity from the server-side session. POST /logout invalidates that session and regenerates its CSRF token. The guest login routes and public health endpoint are the intentional public surface; the root redirects to the protected dashboard.

There is no public account registration. A trusted operator provisions a named account using the interactive artisan command; the existing User model hashes the password. Phase 2 enforces global role permissions on business routes; institution-level permissions are not yet implemented.

## Phase 2 authorization

The role and permission enums define an allowlist. AppServiceProvider registers each permission as a Laravel gate; each business route requires auth and can:workspace.view, with an additional permission for writes, deletes, downloads and reports. A denied gate returns 403 before the controller runs. The Blade @can checks hide unavailable actions and render assessment results read-only, but are not the security boundary.

User.role defaults to viewer at the database and model layers and is not mass assignable. Role provisioning and changes are trusted server CLI operations only. Invalid role values deny access. Global roles do not imply institution membership.

Evidence upload assigns uploaded_by from the authenticated account and prohibits client-supplied review state. Review is a separate POST under a role-and-record gate, with an atomic conditional database update recording reviewer and timestamp. Self-review, legacy evidence without uploader attribution, repeated review and missing files are rejected. Reviewer and administrator can download via authenticated private-disk access. Role permissions do not establish tenant isolation or content safety scanning; legacy storage and orphan cleanup remain operational concerns. Production audit logging, revocation, and scope review remain pending.

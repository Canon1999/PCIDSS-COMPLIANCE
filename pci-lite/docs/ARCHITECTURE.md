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

Add authentication, role-based authorisation and institution-level access boundaries; protect uploaded files behind authorised routes and private object storage; add audit events and retention policies; configure backups, TLS, monitoring and secrets; test file upload/scan procedures; and review implementation against the organisation's applicable PCI DSS validation requirements. Never store sensitive authentication data or unmasked cardholder data in this app.

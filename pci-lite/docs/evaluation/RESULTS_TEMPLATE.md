# Evaluation results — fill from actual runs only

Revision: NOT MEASURED | CI run: NOT MEASURED | Date: NOT MEASURED
Environment: CPU/RAM, OS, PHP, Laravel, DB/cache/session driver, Python,
browser version/viewport, network mode, fixture cardinality, sample count.

| Measure | Baseline Phase 11 | Phase 12 result | Evidence link |
|---|---:|---|---|
| Regression tests passed | 335 | NOT MEASURED | |
| Assertions | 2568 | NOT MEASURED | |
| Failed/skipped | 0 | NOT MEASURED | |
| HTTP cases passed | not measured | NOT MEASURED | |
| Dashboard latency p50/p95/max ms | not measured | NOT MEASURED | |
| Concurrency cases | not measured | NOT MEASURED | |
| Browser cases | not measured | NOT MEASURED | |
| Unassisted task success | not measured | NOT MEASURED | |

## Usability and comparative evaluation (consent first)

Use anonymous participant codes; proposed 5–8 consenting reviewers/assessors,
not representative of all banks. Record actual demographics only in aggregate
where necessary. Provide the same synthetic institution case and manual
spreadsheet checklist; counterbalance manual vs application order where feasible.
Measure completion time from task start to valid outcome, errors and help needed.
Stop on discomfort, do not collect passwords or screenshots showing credentials.

| Task | Objective acceptance |
|---|---|
| Sign in with MFA | Reach own workspace |
| Find assessment and upload proof | Correct tenant and checkpoint; quarantined |
| Review evidence | Authorized independent reviewer only |
| Record decision and gap | Expected readiness and gap record |
| Find report and monitoring alert | Correct tenant/assessment |
| Request access change | Pending only, not applied by web request |

Raw anonymous columns: participant_code, task_id, method, success (0/1),
unassisted (0/1), duration_seconds, error_count, issue_code. Record task
abandonment as unsuccessful; report median time for successful attempts
separately and do not erase failed attempts. Report denominator and limitations.

## Manual accessibility and release review

- [ ] Tab order and visible focus; skip-to-content; keyboard-only login/MFA/forms.
- [ ] Labels, error announcements, readable text and contrast; 200% zoom.
- [ ] Tables scroll independently on narrow viewport; no clipped controls.
- [ ] Screen reader basic task completion; record browser/assistive technology.
- [ ] Authorized real scanner, production database parallel mutation tests.
- [ ] Staging HTTPS, secure cookie configuration, dependency audit, backup restore.
- [ ] Review audit retention/immutability, operational separation and availability.

## Defect register

| ID | Scenario | Observed result | Severity | Fix owner | Retest evidence |
|---|---|---|---|---|---|
| | | | | | |

Never report simulated results as empirical observations. Document screenshots
only if they contain no credentials, secrets, real data or participant identifiers.

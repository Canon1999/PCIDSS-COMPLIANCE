# Phase 12 — PCI-Lite system evaluation protocol

Baseline: Phase 11 commit 33f1df5c91d6e62610ea897f007423e874a5d5c8, GitHub Actions run
52273804430: 335 tests, 2,568 assertions passed. The proposed Phase 12 results are
**not measured** at preparation. Record the eventual exact Phase 12 SHA, workflow
run, environment and dates. Never treat a synthetic institution as a real bank.

## Research question and experimental design

Can an evidence-driven, lightweight compliance management MVP consistently enforce
access constraints and calculate traceable readiness across its core workflows?
Separate functional correctness, security, performance and usability. The 36
versioned illustrative checkpoints cover 12 PCI DSS requirement families; scores
measure internal readiness, not certification. The 60 legacy demo rows are
excluded from modern readiness.

| Dimension | Method | Predeclared target | Evidence |
|---|---|---|---|
| Functional | Full regression and cross-module journey | 100% pass, no skipped required cases | CI log and test counts |
| Authorization | Route contract plus role and tenant denial checks | Zero unauthorized reads/writes in tested cases | CI log, test IDs |
| Authentication/session | Live HTTP challenge, replay, CSRF, logout, cookie flags | All seven cases pass | Redacted JSON |
| Concurrency | Two independent sessions submit one TOTP at the same time | Exactly one authenticates, other denied, no 5xx | Optional multi-worker run |
| Scoring | Independent expected outcomes in cross-module journey | 2% readiness, 5% coverage, 34 unassessed, one gap, one task | Assertions |
| Performance | 20 sequential dashboard requests, 1 assessment/tenant, loopback | p95 ≤ 2,000 ms (provisional engineering budget) | Redacted JSON |
| Scaling | Repeat 1, 10, 50, 100 assessments/tenant, ≥ 30 samples, three fresh runs each | Report measured p50/p95/max and failures; no extrapolation | Redacted JSON and environment |
| Browser | Chromium desktop and mobile viewport navigation/form | 3 cases pass | Optional browser JSON |
| Usability | Scripted tasks with consenting representative users | ≥80% unassisted task completion, report size and uncertainty | Anonymous task sheet |
| Accessibility | Keyboard, zoom, labels, focus, contrast, responsive overflow and screen-reader review | No blocking issue on critical path | Manual checklist |
| Deployment | TLS, security headers, session/cache config, DB concurrency, backup restore, real scanner, audit retention and recovery drills | All mandatory go-live checks pass | Phase 13/staging evidence |

The thresholds are proposed evaluation targets, not PCI DSS requirements and not
measured results. A failure must be recorded with a reproducible case, severity,
owner and retest; do not omit failures or revise the target after observing results.
No production, public network or real financial data is authorized for testing.

## Code and tools

- SystemValidationTest.php — default-deny route contract, step-up guard, real
  password→TOTP login, assessment→quarantine→mock scanner→independent review→
  scoring→remediation→monitor→report, cross-tenant denials, stale revision and audit.
- scripts/evaluate.sh — disposable SQLite database, random key and accounts,
  database-backed cache and sessions; loopback PHP webserver, cleanup on exit.
- scripts/evaluation_fixture.php — two invented institutions, local administrator,
  foreign reviewer, 1–100 assessments per tenant and 36 result rows per assessment.
  No PAN, customer records, transactions, real credentials or payments.
- scripts/evaluation_http.py — stdlib HTTP client; requests actually traverse
  HTTP, cookies, sessions and CSRF middleware. Uses independent session jars,
  independently computed TOTP and refuses non-loopback targets. No credentials,
  cookies, response bodies or debug logs in the redacted JSON.
- scripts/evaluation_browser.py — optional Playwright Chromium check using
  fresh generated credentials, desktop/mobile viewports and real forms.
- scripts/test_evaluation_http.py — self-tests for the harness.

## Repeatable runs

Use a **disposable fresh checkout**, Linux, PHP 8.4/Composer, locked vendor
dependencies, Python 3, curl and setsid; an unused port 8765; no cached config and
never a production environment. The script creates only a temporary database
and ephemeral credentials and removes them on exit. Do not publish whole app
logs, fixture JSON, .env, session rows, storage contents or debug traces. Treat
the checkout as disposable and delete it after evaluation. Use a fresh output
filename per run. Normal CI executes the feature suite and HTTP gate.

```sh
cd pci-lite
composer install --prefer-dist --no-interaction
cp .env.example .env
php artisan key:generate --force
php artisan config:clear
php artisan test
(cd scripts && python3 -m unittest -v test_evaluation_http.py)
PCI_LITE_DISPOSABLE_CHECKOUT=yes EVALUATION_P95_BUDGET_MS=2000 \
  bash scripts/evaluate.sh /tmp/pci-lite-http-01.json "$(git rev-parse HEAD)"
# Separate fresh run — scale on the SAME recorded runner.
PCI_LITE_DISPOSABLE_CHECKOUT=yes EVALUATION_ASSESSMENTS=50 EVALUATION_SAMPLES=30 \
  bash scripts/evaluate.sh /tmp/pci-lite-scale-50-01.json "$(git rev-parse HEAD)"
# Separate fresh run — genuine parallel requests with multiple PHP workers.
PCI_LITE_DISPOSABLE_CHECKOUT=yes EVALUATION_WORKERS=4 EVALUATION_RACE=1 \
  bash scripts/evaluate.sh /tmp/pci-lite-race-01.json "$(git rev-parse HEAD)"
# Optional separate fresh run with approved Playwright/Chromium installed
# in a dedicated Python virtual environment; record their exact versions.
PCI_LITE_DISPOSABLE_CHECKOUT=yes EVALUATION_MODE=browser \
  bash scripts/evaluate.sh /tmp/pci-lite-browser-01.json "$(git rev-parse HEAD)"
```

The optional browser run requires the Python Playwright package and matching
Chromium installed in advance; use vetted versions per your environment. No
third-party browser dependency is automatically installed in the existing CI.
The race checks concurrent requests, not guaranteed overlapping SQL statements.
SQLite locking is not equivalent to MySQL/PostgreSQL row locks; repeat race and
assessment/approval concurrent updates on the actual deployment DB in Phase 13.
The HTTP test intentionally uses plain loopback HTTP so Secure-cookie and TLS
checks are deferred; check production cookies on HTTPS in staging. On the
Linux CI runner, single-user p95 uses nearest-rank quantile, includes real HTTP
round-trip and server-rendering time, not WAN latency. Benchmarks are not
capacity limits. The optional scale and race runs are not CI gates yet.

## Additional security cases and acceptance gates

Test with authorized isolated staging only:

- Session fixation and old-cookie replay after password change/MFA reset (logout replay is covered by HTTP-07);
  tamper cookies and test Secure/HttpOnly/SameSite over actual HTTPS.
- Cross-tenant access to each object and export, all four roles, missing/stale MFA,
  audit failures, evidence tampering, validation/forged metadata, CSV formula
  injection, CSRF and escaped user-controlled HTML. See TRACEABILITY.csv.
- Repeat two simultaneous MFA consumptions, duplicate reviews, conflicting
  assessment revisions and duplicate access approvals against the production DB;
  require one accepted mutation per expected revision and audit consistency.
- Run locked dependency audit (`composer audit --locked`), verify SCA exceptions are justified, validate
  secrets/configuration, inspect deployment TLS, backup recovery and actual
  malware scanner fail-closed behaviour. No unsanctioned scans.
- A critical/high unresolved security defect blocks production release.
  Passing CI is not a penetration test or independent assurance.

## Dissertation evaluation

Use the results template and traceability matrix. In Chapter 4 describe
environment, data generator, test procedure, measured results and threats
to validity. Use the pass rate = passed / executed × 100, decision coverage =
assessed checkpoints / total × 100 (internal scoring methodology), median/p95
latency in ms and task success = unassisted successful attempts / attempts × 100.
Do not confuse test pass rate and assessment readiness. Compare the artifact
against a documented manual workflow using identical synthetic cases and record
time, decisions and errors, not estimated time savings. Independent manual
scoring by a reviewer is the comparison baseline. Disclose sample size, runner
hardware, database, browser, no real financial data, no actual bank deployment
and the mocked scanner in the integration test. Record consent and aggregate
participant responses; do not collect identifiable account or bank information.

Sources for orientation (not claims of conformity): PCI SSC, "Just Published:
PCI DSS v4.0.1" (2024),
https://blog.pcisecuritystandards.org/just-published-pci-dss-v4-0-1 ;
OWASP Web Security Testing Guide v4.2,
https://owasp.org/www-project-web-security-testing-guide/v42/ ;
OWASP CSRF test guidance,
https://wstg.owasp.org/v42/4-Web_Application_Security_Testing/06-Session_Management_Testing/05-Testing_for_Cross_Site_Request_Forgery/ .
Consult the actual current PCI DSS standard and an assessor for production
scope and requirement-specific evaluation.

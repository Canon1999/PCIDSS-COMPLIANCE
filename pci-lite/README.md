# PCI-Lite

PCI-Lite is a Laravel web application MVP for organising PCI DSS readiness work. It records institutions, assessment outcomes and evidence, calculates an internal score, and exports assessment results.

> PCI-Lite is an assessment management aid. It does not certify PCI DSS compliance or replace an applicable validation programme or an authorised assessor.

## Run locally

Requires PHP 8.3+ and Composer.

```bash
cd pci-lite
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

Open [http://localhost:8000](http://localhost:8000). SQLite is the local default, so no database server is needed. Seed records are demonstration data and can be created again safely with `php artisan db:seed`.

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

This is an early MVP, not suitable for production use with sensitive cardholder data. It does not yet include login, role-based access, tenant isolation, audit logging, retention controls, malware scanning, or hardened private file delivery. Do not upload cardholder data or sensitive production evidence. Add authentication and authorization before deployment beyond a trusted local demo.

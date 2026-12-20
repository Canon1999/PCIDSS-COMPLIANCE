# Demo data

The Laravel application uses `Database\Seeders\PciLiteSeeder` to create repeatable demonstration records:

- 60 illustrative checkpoint records grouped under the 12 PCI DSS requirements.
- 3 example institutions.
- 1 example assessment per institution, with a result row for each checkpoint.

The checkpoint labels and descriptions are demonstration placeholders, not official PCI DSS control text. Replace or map them to the applicable PCI DSS release and validation programme before using the system for an actual assessment.

## Load the demo data

From `pci-lite/`:

```bash
php artisan migrate --seed
```

To clear the local database and rebuild the demo dataset:

```bash
php artisan migrate:fresh --seed
```

The seeder is safe to rerun: it creates missing demonstration records without resetting existing assessment outcomes.

## Verify

```bash
php artisan tinker --execute='echo App\Models\PciControl::count();'
php artisan tinker --execute='echo App\Models\Institution::count();'
php artisan tinker --execute='echo App\Models\Assessment::count();'
php artisan tinker --execute='echo App\Models\AssessmentResult::count();'
```

The assessment scoring rules are documented in [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md). PCI-Lite scores are internal progress indicators only and do not establish or certify PCI DSS compliance.

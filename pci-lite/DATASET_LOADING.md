# 📥 How to Add the Dataset to Your Laravel Application

This guide provides **three methods** to populate your PCI-Lite database with the evaluation dataset, from simplest to most integrated.

---

## 🚀 Method 1: Direct SQL Import (Easiest & Fastest)

### Step 1: Create SQL File

Create a file called `pci_dataset.sql` in your project root and paste the dataset SQL.

### Step 2: Import Using Laravel

```bash
# Clear existing tables and run migrations
php artisan db:wipe
php artisan migrate

# Import the SQL file directly
mysql -u root -p your_database_name < pci_dataset.sql

# Or use Laravel Tinker
php artisan tinker
>>> DB::unprepared(file_get_contents('pci_dataset.sql'));
```

### Step 3: Verify Import

```sql
SELECT COUNT(*) FROM institutions;      -- Should be 5
SELECT COUNT(*) FROM pci_controls;      -- Should be 50
SELECT COUNT(*) FROM assessments;       -- Should be 20
SELECT COUNT(*) FROM evidence;          -- Should be ~200
SELECT COUNT(*) FROM assessment_results; -- Should be 1000
SELECT COUNT(*) FROM audit_readiness;   -- Should be 20
```

**Pros**: Fast, straightforward  
**Cons**: Less flexible, not version-controlled

---

## 📦 Method 2: Create Laravel Seeders (Recommended)

### Step 1: Generate Seeder

```bash
php artisan make:seeder PCIComplianceSeeder
```

### Step 2: Add Data to Seeder

Edit `database/seeders/PCIComplianceSeeder.php`:

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class PCIComplianceSeeder extends Seeder
{
    public function run()
    {
        // 1. Clear existing data
        DB::table('institutions')->truncate();
        DB::table('pci_controls')->truncate();
        DB::table('assessments')->truncate();
        DB::table('evidence')->truncate();
        DB::table('assessment_results')->truncate();
        DB::table('audit_readiness')->truncate();

        // 2. Insert Institutions
        $institutions = [
            ['institution_name' => 'Alpha Commercial Bank', 'institution_type' => 'Commercial Bank'],
            ['institution_name' => 'Beta Building Society', 'institution_type' => 'Building Society'],
            ['institution_name' => 'Gamma Microfinance', 'institution_type' => 'Microfinance Institution'],
            ['institution_name' => 'Delta Savings Bank', 'institution_type' => 'Commercial Bank'],
            ['institution_name' => 'Omega Finance House', 'institution_type' => 'Finance House'],
        ];
        
        foreach ($institutions as $institution) {
            DB::table('institutions')->insert(array_merge($institution, ['created_at' => now()]));
        }

        // 3. Insert PCI DSS Controls (50 total)
        $requirements = [
            '1' => 'Network Security',
            '2' => 'Configuration Management',
            '3' => 'Data Protection',
            '4' => 'Data Transmission',
            '5' => 'Malware Protection',
            '6' => 'Secure Development',
            '7' => 'Access Control',
            '8' => 'Authentication',
            '9' => 'Physical Security',
            '10' => 'Logging',
            '11' => 'Security Testing',
            '12' => 'Policy',
        ];

        $controls = [
            // Requirement 1
            ['requirement_number' => '1', 'control_code' => '1.1', 'control_description' => 'Firewall and router configuration standards', 'category' => 'Network Security'],
            ['requirement_number' => '1', 'control_code' => '1.2', 'control_description' => 'Network segmentation implementation', 'category' => 'Network Security'],
            ['requirement_number' => '1', 'control_code' => '1.3', 'control_description' => 'DMZ configuration and protection', 'category' => 'Network Security'],
            ['requirement_number' => '1', 'control_code' => '1.4', 'control_description' => 'Router security and access control', 'category' => 'Network Security'],
            // Requirement 2
            ['requirement_number' => '2', 'control_code' => '2.1', 'control_description' => 'Default password removal', 'category' => 'Configuration Management'],
            ['requirement_number' => '2', 'control_code' => '2.2', 'control_description' => 'Secure configuration standards', 'category' => 'Configuration Management'],
            ['requirement_number' => '2', 'control_code' => '2.3', 'control_description' => 'Regular configuration reviews', 'category' => 'Configuration Management'],
            ['requirement_number' => '2', 'control_code' => '2.4', 'control_description' => 'System hardening baselines', 'category' => 'Configuration Management'],
            // Requirement 3
            ['requirement_number' => '3', 'control_code' => '3.1', 'control_description' => 'PAN encryption at rest', 'category' => 'Data Protection'],
            ['requirement_number' => '3', 'control_code' => '3.2', 'control_description' => 'Key management and rotation', 'category' => 'Data Protection'],
            ['requirement_number' => '3', 'control_code' => '3.3', 'control_description' => 'Data retention policies', 'category' => 'Data Protection'],
            ['requirement_number' => '3', 'control_code' => '3.4', 'control_description' => 'Tokenization implementation', 'category' => 'Data Protection'],
            // Requirement 4
            ['requirement_number' => '4', 'control_code' => '4.1', 'control_description' => 'TLS implementation for data in transit', 'category' => 'Data Transmission'],
            ['requirement_number' => '4', 'control_code' => '4.2', 'control_description' => 'Secure transmission protocols', 'category' => 'Data Transmission'],
            ['requirement_number' => '4', 'control_code' => '4.3', 'control_description' => 'Certificate management', 'category' => 'Data Transmission'],
            ['requirement_number' => '4', 'control_code' => '4.4', 'control_description' => 'VPN security configuration', 'category' => 'Data Transmission'],
            // Requirement 5
            ['requirement_number' => '5', 'control_code' => '5.1', 'control_description' => 'Anti-malware deployment', 'category' => 'Malware Protection'],
            ['requirement_number' => '5', 'control_code' => '5.2', 'control_description' => 'Malware monitoring and detection', 'category' => 'Malware Protection'],
            ['requirement_number' => '5', 'control_code' => '5.3', 'control_description' => 'Endpoint protection and EDR', 'category' => 'Malware Protection'],
            ['requirement_number' => '5', 'control_code' => '5.4', 'control_description' => 'Signature and definition updates', 'category' => 'Malware Protection'],
            // Requirement 6
            ['requirement_number' => '6', 'control_code' => '6.1', 'control_description' => 'Secure SDLC implementation', 'category' => 'Secure Development'],
            ['requirement_number' => '6', 'control_code' => '6.2', 'control_description' => 'Vulnerability scanning', 'category' => 'Secure Development'],
            ['requirement_number' => '6', 'control_code' => '6.3', 'control_description' => 'Patch management process', 'category' => 'Secure Development'],
            ['requirement_number' => '6', 'control_code' => '6.4', 'control_description' => 'Code review requirements', 'category' => 'Secure Development'],
            ['requirement_number' => '6', 'control_code' => '6.5', 'control_description' => 'Penetration testing', 'category' => 'Secure Development'],
            // Requirement 7
            ['requirement_number' => '7', 'control_code' => '7.1', 'control_description' => 'Least privilege principle', 'category' => 'Access Control'],
            ['requirement_number' => '7', 'control_code' => '7.2', 'control_description' => 'Role-based access control', 'category' => 'Access Control'],
            ['requirement_number' => '7', 'control_code' => '7.3', 'control_description' => 'Privileged access reviews', 'category' => 'Access Control'],
            ['requirement_number' => '7', 'control_code' => '7.4', 'control_description' => 'Access documentation and logging', 'category' => 'Access Control'],
            // Requirement 8
            ['requirement_number' => '8', 'control_code' => '8.1', 'control_description' => 'Unique user identification', 'category' => 'Authentication'],
            ['requirement_number' => '8', 'control_code' => '8.2', 'control_description' => 'MFA implementation', 'category' => 'Authentication'],
            ['requirement_number' => '8', 'control_code' => '8.3', 'control_description' => 'Password complexity requirements', 'category' => 'Authentication'],
            ['requirement_number' => '8', 'control_code' => '8.4', 'control_description' => 'Session management', 'category' => 'Authentication'],
            ['requirement_number' => '8', 'control_code' => '8.5', 'control_description' => 'Account lockout policies', 'category' => 'Authentication'],
            // Requirement 9
            ['requirement_number' => '9', 'control_code' => '9.1', 'control_description' => 'Physical access controls', 'category' => 'Physical Security'],
            ['requirement_number' => '9', 'control_code' => '9.2', 'control_description' => 'Visitor management and logs', 'category' => 'Physical Security'],
            ['requirement_number' => '9', 'control_code' => '9.3', 'control_description' => 'CCTV monitoring', 'category' => 'Physical Security'],
            ['requirement_number' => '9', 'control_code' => '9.4', 'control_description' => 'Asset tracking and management', 'category' => 'Physical Security'],
            // Requirement 10
            ['requirement_number' => '10', 'control_code' => '10.1', 'control_description' => 'Comprehensive log collection', 'category' => 'Logging'],
            ['requirement_number' => '10', 'control_code' => '10.2', 'control_description' => 'Log retention period', 'category' => 'Logging'],
            ['requirement_number' => '10', 'control_code' => '10.3', 'control_description' => 'SIEM monitoring and correlation', 'category' => 'Logging'],
            ['requirement_number' => '10', 'control_code' => '10.4', 'control_description' => 'Regular log review', 'category' => 'Logging'],
            // Requirement 11
            ['requirement_number' => '11', 'control_code' => '11.1', 'control_description' => 'Vulnerability assessment', 'category' => 'Security Testing'],
            ['requirement_number' => '11', 'control_code' => '11.2', 'control_description' => 'Penetration testing', 'category' => 'Security Testing'],
            ['requirement_number' => '11', 'control_code' => '11.3', 'control_description' => 'IDS/IPS implementation', 'category' => 'Security Testing'],
            ['requirement_number' => '11', 'control_code' => '11.4', 'control_description' => 'Security monitoring tools', 'category' => 'Security Testing'],
            // Requirement 12
            ['requirement_number' => '12', 'control_code' => '12.1', 'control_description' => 'Information security policy', 'category' => 'Policy'],
            ['requirement_number' => '12', 'control_code' => '12.2', 'control_description' => 'Risk assessment process', 'category' => 'Policy'],
            ['requirement_number' => '12', 'control_code' => '12.3', 'control_description' => 'Incident response plan', 'category' => 'Policy'],
            ['requirement_number' => '12', 'control_code' => '12.4', 'control_description' => 'Security awareness training', 'category' => 'Policy'],
        ];

        foreach ($controls as $control) {
            DB::table('pci_controls')->insert(array_merge($control, ['created_at' => now()]));
        }

        // 4. Insert Assessments
        $institutionIds = DB::table('institutions')->pluck('id')->toArray();
        $dates = ['2026-01-15', '2026-04-15', '2026-07-15', '2026-10-15'];
        
        foreach ($institutionIds as $institutionId) {
            foreach ($dates as $date) {
                DB::table('assessments')->insert([
                    'institution_id' => $institutionId,
                    'assessment_date' => $date,
                    'status' => 'Completed',
                    'created_at' => now()
                ]);
            }
        }

        // 5. Insert Evidence Records
        $assessmentIds = DB::table('assessments')->pluck('id')->toArray();
        $controlIds = DB::table('pci_controls')->pluck('id')->toArray();
        
        $evidenceTypes = ['Network Diagram', 'Firewall Policy', 'Router Configuration', 
                         'Segmentation Diagram', 'Configuration Standard', 'Hardening Guide',
                         'Review Report', 'Audit Log', 'Encryption Policy', 'Key Management'];
        
        $evidenceCount = 0;
        foreach ($assessmentIds as $assessmentId) {
            foreach (array_slice($controlIds, 0, 10) as $controlId) {
                $evidenceCount++;
                if ($evidenceCount > 250) break 2;
                
                $validated = rand(0, 10) > 2;
                $qualityScore = rand(40, 95);
                
                DB::table('evidence')->insert([
                    'assessment_id' => $assessmentId,
                    'control_id' => $controlId,
                    'evidence_type' => $evidenceTypes[array_rand($evidenceTypes)],
                    'file_name' => 'evidence_' . rand(1000, 9999) . '.pdf',
                    'file_path' => 'uploads/evidence_' . rand(1000, 9999) . '.pdf',
                    'validated' => $validated,
                    'created_at' => now()
                ]);
            }
        }

        echo "✅ PCI Compliance dataset loaded successfully!\n";
        echo "   - 5 Institutions\n";
        echo "   - 50 Controls\n";
        echo "   - 20 Assessments\n";
        echo "   - 200+ Evidence Records\n";
    }
}
```

### Step 3: Update DatabaseSeeder

Edit `database/seeders/DatabaseSeeder.php`:

```php
public function run(): void
{
    $this->call([
        PCIComplianceSeeder::class,
    ]);
}
```

### Step 4: Run Seeder

```bash
php artisan db:seed
```

**Pros**: Reusable, version-controlled, Laravel-native  
**Cons**: Slightly more complex initial setup

---

## 🎯 Method 3: Use Migrations with Seed Data

### Step 1: Create Migration

```bash
php artisan make:migration seed_pci_data --create=seed_data
```

### Step 2: Add Data in Migration

Edit the migration file and add the same logic as Method 2.

### Step 3: Run Migration

```bash
php artisan migrate
```

**Pros**: Always-available data, part of schema versioning  
**Cons**: Less flexible for updates

---

## ✅ Verification Checklist

After loading data, verify in a terminal:

```bash
php artisan tinker

# Check data counts
>>> DB::table('institutions')->count();
5

>>> DB::table('pci_controls')->count();
50

>>> DB::table('assessments')->count();
20

>>> DB::table('evidence')->count();
# Should be ~200
```

Or run SQL queries:

```sql
SELECT COUNT(*) FROM institutions;
SELECT COUNT(*) FROM pci_controls;
SELECT COUNT(*) FROM assessments;
SELECT COUNT(*) FROM evidence;
SELECT COUNT(*) FROM assessment_results;
SELECT COUNT(*) FROM audit_readiness;
```

---

## 🚀 Quick Start (One Command)

```bash
# 1. Run migrations
php artisan migrate

# 2. Seed the database
php artisan db:seed --class=PCIComplianceSeeder

# 3. Done! Check the dashboard at http://localhost:8000/dashboard
```

---

## 📁 File Structure

```
PCIDSS-COMPLIANCE/pci-lite/
├── database/
│   ├── migrations/
│   │   └── [timestamp]_create_*.php
│   └── seeders/
│       ├── DatabaseSeeder.php        ← Updated
│       └── PCIComplianceSeeder.php   ← New seeder file
├── Dockerfile
├── start.sh
└── ...
```

---

## 🎯 Which Method to Use?

| Method | Best For | Difficulty |
|--------|----------|------------|
| **Method 1: SQL Import** | Quick testing | ⭐ Easy |
| **Method 2: Seeder** | Production & dissertations | ⭐⭐ Medium |
| **Method 3: Migration** | Always-versioned data | ⭐⭐⭐ Advanced |

**Recommendation**: Use **Method 2 (Seeder)** for your dissertation because it's version-controlled, reusable, and the Laravel standard.

---

## 📝 Next Steps

1. Create `PCIComplianceSeeder.php` with the code above
2. Run `php artisan db:seed --class=PCIComplianceSeeder`
3. Visit dashboard to verify data loaded
4. Test assessment runs and report generation
5. Capture screenshots for your dissertation

Your dataset is now ready for evaluation! 🚀

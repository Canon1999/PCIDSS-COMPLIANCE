<?php

use App\Compliance\PciLiteFrameworkV1;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pci_controls', function (Blueprint $table) {
            $table->string('framework_version', 40)->default(PciLiteFrameworkV1::LEGACY)->index();
            $table->text('recommendation')->nullable();
        });
        Schema::table('assessments', function (Blueprint $table) {
            $table->string('framework_version', 40)->default(PciLiteFrameworkV1::LEGACY);
            $table->unsignedInteger('result_revision')->default(0);
        });
        Schema::table('assessment_results', function (Blueprint $table) {
            $table->unsignedBigInteger('assessed_by')->nullable();
            $table->timestamp('assessed_at')->nullable();
            $table->string('remediation_owner', 120)->nullable();
            $table->date('remediation_due_on')->nullable();
            $table->text('remediation_action')->nullable();
        });
        // Freeze the original checklist. Later catalog releases require new IDs/version.
        DB::table('pci_controls')->insert(PciLiteFrameworkV1::rows());
    }

    public function down(): void
    {
        // Do not cascade away real assessments, results, or evidence by rolling back a catalog.
        if (DB::table('assessments')->where('framework_version', '!=', PciLiteFrameworkV1::LEGACY)->exists()
            || DB::table('assessment_results')->whereIn('pci_control_id', DB::table('pci_controls')->where('framework_version', PciLiteFrameworkV1::VERSION)->select('id'))->exists()
            || DB::table('evidence')->whereIn('pci_control_id', DB::table('pci_controls')->where('framework_version', PciLiteFrameworkV1::VERSION)->select('id'))->exists()) {
            throw new RuntimeException('Preserve assessment history; catalog rollback refused.');
        }
        DB::table('pci_controls')->where('framework_version', PciLiteFrameworkV1::VERSION)->delete();
        Schema::table('assessment_results', function (Blueprint $table) {
            $table->dropColumn(['assessed_by', 'assessed_at', 'remediation_owner', 'remediation_due_on', 'remediation_action']);
        });
        Schema::table('assessments', fn (Blueprint $table) => $table->dropColumn(['framework_version', 'result_revision']));
        Schema::table('pci_controls', function (Blueprint $table) {
            $table->dropIndex(['framework_version']);
            $table->dropColumn(['framework_version', 'recommendation']);
        });
    }
};

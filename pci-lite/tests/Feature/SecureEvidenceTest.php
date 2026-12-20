<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\User;
use App\Services\EvidenceScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecureEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function setupEvidence(): array
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Test institution', 'institution_type' => 'Bank', 'status' => 'Active']);
        $assessment = Assessment::create(['institution_id' => $bank->id, 'title' => 'Test assessment',
            'assessment_date' => '2026-12-20', 'status' => 'Draft']);
        $uploader = User::factory()->create(['role' => 'assessor']);
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach ([$uploader, $admin] as $user) {
            $user->institutions()->attach($bank->id);
        }
        $this->actingAsVerified($uploader);
        return [$bank, $assessment, $uploader, $admin];
    }

    private function payload(Assessment $assessment, array $override = []): array
    {
        return array_replace(['assessment_id' => $assessment->id, 'title' => 'Synthetic evidence',
            'evidence_type' => 'Document', 'file' => UploadedFile::fake()->createWithContent('proof.txt', 'Synthetic evidence bytes')], $override);
    }

    private function upload(Assessment $assessment, array $override = []): Evidence
    {
        $this->post(route('evidence.store'), $this->payload($assessment, $override))->assertRedirect(route('evidence.index'));
        return Evidence::latest('id')->firstOrFail();
    }

    private function operate(Evidence $evidence, string $action, int $exit = 0): void
    {
        $this->artisan('pci-lite:evidence', ['id' => (string) $evidence->id, 'action' => $action])
            ->expectsConfirmation("Confirm {$action} for evidence #{$evidence->id}?", 'yes')->assertExitCode($exit);
    }

    private function scan(Evidence $evidence, string $result = 'clean'): void
    {
        $this->mock(EvidenceScanner::class)->shouldReceive('scan')->once()->with('Synthetic evidence bytes')->andReturn($result);
        $this->operate($evidence, 'scan', $result === 'clean' ? 0 : 1);
    }

    public function test_upload_is_encrypted_hashed_and_quarantined(): void
    {
        [, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $this->assertSame('pending', $item->scan_status);
        $this->assertSame(hash('sha256', 'Synthetic evidence bytes'), $item->sha256);
        $this->assertSame(strlen('Synthetic evidence bytes'), $item->byte_size);
        $cipher = Storage::disk('local')->get($item->file_path);
        $this->assertStringNotContainsString('Synthetic evidence bytes', $cipher);
        $this->assertSame('Synthetic evidence bytes', Crypt::decryptString($cipher));
        $this->assertStringEndsWith('.enc', $item->file_path);
        $this->actingAsVerified($admin)->get(route('evidence.download', $item))->assertForbidden();
        $this->post(route('evidence.review', $item))->assertForbidden();
        $this->get('/storage/'.$item->file_path)->assertNotFound();
    }

    public function test_invalid_uploads_and_forged_security_metadata_are_rejected(): void
    {
        [, $assessment] = $this->setupEvidence();
        foreach ([
            UploadedFile::fake()->createWithContent('fake.pdf', 'not really a PDF'),
            UploadedFile::fake()->createWithContent('unsafe..txt', 'plain text'),
            UploadedFile::fake()->createWithContent('document.docx', 'unsupported'),
            UploadedFile::fake()->createWithContent('empty.txt', ''),
            UploadedFile::fake()->createWithContent('binary.txt', "bad\0data"),
            UploadedFile::fake()->create('large.txt', 10241, 'text/plain'),
        ] as $file) {
            $this->post(route('evidence.store'), $this->payload($assessment, ['file' => $file]))
                ->assertSessionHasErrors('file');
        }
        $this->post(route('evidence.store'), $this->payload($assessment, [
            'scan_status' => 'clean', 'sha256' => str_repeat('a', 64), 'version_number' => 9, 'retention_hold' => true,
        ]))->assertSessionHasErrors(['scan_status', 'sha256', 'version_number', 'retention_hold']);
        $this->assertDatabaseCount('evidence', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_missing_scanner_fails_closed(): void
    {
        [, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        config(['evidence.clamav_binary' => '/nonexistent/scanner']);
        $this->operate($item, 'scan', 1);
        $this->assertSame('error', $item->fresh()->scan_status);
        $this->actingAsVerified($admin)->get(route('evidence.download', $item))->assertForbidden();
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'evidence.scan_error', 'resource_id' => $item->id]);
    }

    public function test_blocked_scan_does_not_release_file(): void
    {
        [, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $this->scan($item, 'blocked');
        $this->assertSame('blocked', $item->fresh()->scan_status);
        $this->actingAsVerified($admin)->get(route('evidence.download', $item))->assertForbidden();
        $this->post(route('evidence.review', $item))->assertForbidden();
    }

    public function test_clean_scan_allows_exact_download_and_independent_review(): void
    {
        [, $assessment, $uploader, $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $this->scan($item);
        $uploader->forceFill(['role' => 'administrator'])->save();
        $this->actingAsVerified($uploader)->post(route('evidence.review', $item))->assertForbidden();
        $this->actingAsVerified($admin);
        $download = $this->get(route('evidence.download', $item))->assertOk();
        $this->assertSame('Synthetic evidence bytes', $download->streamedContent());
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->post(route('evidence.review', $item))->assertRedirect();
        $this->assertSame($admin->id, $item->fresh()->reviewed_by);
        $this->assertStringNotContainsString('Synthetic evidence bytes', DB::table('security_audit_logs')->get()->toJson());
    }

    public function test_ciphertext_tamper_requarantines_clean_record(): void
    {
        [, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $this->scan($item);
        Storage::disk('local')->put($item->file_path, Crypt::encryptString('Different bytes'));
        $this->actingAsVerified($admin)->get(route('evidence.download', $item))->assertStatus(409);
        $this->assertSame('integrity_failed', $item->fresh()->scan_status);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'evidence.integrity_failed', 'resource_id' => $item->id]);
        $this->post(route('evidence.review', $item))->assertForbidden();
    }

    public function test_new_version_preserves_old_file_and_requires_separate_scan(): void
    {
        [, $assessment] = $this->setupEvidence();
        $old = $this->upload($assessment);
        $this->scan($old);
        $cipher = Storage::disk('local')->get($old->file_path);
        $next = $this->upload($assessment, ['previous_evidence_id' => $old->id]);
        $this->assertSame(2, $next->version_number);
        $this->assertEquals($old->id, $next->previous_evidence_id);
        $this->assertSame('pending', $next->scan_status);
        $this->assertNotSame($old->file_path, $next->file_path);
        $this->assertSame($cipher, Storage::disk('local')->get($old->file_path));
        $this->post(route('evidence.store'), $this->payload($assessment, ['previous_evidence_id' => $old->id]))->assertStatus(409);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_version_must_remain_in_same_assessment_and_institution_scope(): void
    {
        [$bank, $assessment, $uploader] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $other = Assessment::create(['institution_id' => $bank->id, 'title' => 'Other assessment',
            'assessment_date' => '2026-12-20', 'status' => 'Draft']);
        $this->post(route('evidence.store'), $this->payload($other, ['previous_evidence_id' => $item->id]))->assertStatus(422);
        $foreign = Institution::create(['name' => 'Other institution', 'institution_type' => 'Bank', 'status' => 'Active']);
        $foreignAssessment = Assessment::create(['institution_id' => $foreign->id, 'title' => 'Foreign assessment',
            'assessment_date' => '2026-12-20', 'status' => 'Draft']);
        $uploader->institutions()->attach($foreign->id);
        $uploader->institutions()->detach($bank->id);
        $this->post(route('evidence.store'), $this->payload($foreignAssessment, ['previous_evidence_id' => $item->id]))->assertNotFound();
        $this->get(route('evidence.create', ['previous_evidence_id' => $item->id]))->assertNotFound();
        $this->post(route('evidence.store'), $this->payload($assessment, ['previous_evidence_id' => $item->id]))->assertNotFound();
        $this->assertDatabaseCount('evidence', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_retirement_preserves_bytes_and_parents_and_blocks_early_purge(): void
    {
        [$bank, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $this->scan($item);
        $this->actingAsVerified($admin)->delete(route('evidence.destroy', $item))->assertRedirect();
        $this->assertNotNull($item->fresh()->retired_at);
        $this->get(route('evidence.download', $item))->assertForbidden();
        $this->delete(route('assessments.destroy', $assessment))->assertStatus(409);
        $this->delete(route('institutions.destroy', $bank))->assertStatus(409);
        $this->operate($item, 'purge', 1);
        Storage::disk('local')->assertExists($item->file_path);
    }

    public function test_retention_hold_blocks_purge_and_release_preserves_metadata(): void
    {
        [, $assessment, , $admin] = $this->setupEvidence();
        $item = $this->upload($assessment);
        $item->forceFill(['retain_until' => now()->subDay()])->save();
        $this->actingAsVerified($admin)->delete(route('evidence.destroy', $item))->assertRedirect();
        $this->operate($item, 'hold');
        $this->operate($item, 'purge', 1);
        Storage::disk('local')->assertExists($item->file_path);
        $this->operate($item, 'release');
        $this->operate($item, 'purge');
        Storage::disk('local')->assertMissing($item->file_path);
        $this->assertNotNull($item->fresh()->purged_at);
        $this->assertSame($item->sha256, $item->fresh()->sha256);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'evidence.purge_requested', 'resource_id' => $item->id]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'evidence.purged', 'resource_id' => $item->id]);
    }

    public function test_legacy_bytes_are_not_retroactively_trusted(): void
    {
        [, $assessment, $uploader, $admin] = $this->setupEvidence();
        $item = Evidence::create(['assessment_id' => $assessment->id, 'title' => 'Legacy',
            'file_name' => 'legacy.txt', 'file_path' => 'evidence/legacy.txt', 'evidence_type' => 'Document']);
        Storage::disk('local')->put($item->file_path, 'old plaintext');
        $item->forceFill(['uploaded_by' => $uploader->id, 'validated' => true])->save();
        $this->actingAsVerified($admin)->get(route('evidence.download', $item))->assertForbidden();
        $this->operate($item, 'scan', 1);
        $this->delete(route('evidence.destroy', $item))->assertRedirect();
        $this->operate($item, 'purge', 1);
        Storage::disk('local')->assertExists($item->file_path);
    }
}

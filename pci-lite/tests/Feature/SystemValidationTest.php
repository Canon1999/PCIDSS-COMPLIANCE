<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureVerifiedSession;
use App\Http\Middleware\PrivateWorkspaceResponse;
use App\Http\Middleware\RequireRecentFactor;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\User;
use App\Services\ComplianceScoringService;
use App\Services\EvidenceScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_workspace_route_security_contract_and_explicit_public_allowlist(): void
    {
        $public = [
            '/' => ['GET', 'HEAD'], 'up' => ['GET', 'HEAD'], 'login' => ['GET', 'HEAD', 'POST'],
            'mfa/challenge' => ['GET', 'HEAD', 'POST'], 'mfa/enroll' => ['GET', 'HEAD'],
            'mfa/activate' => ['POST'], 'mfa/confirm' => ['POST'],
        ];
        $stepUp = ['account.password', 'admin.access.store', 'institutions.destroy', 'assessments.destroy',
            'evidence.download', 'evidence.review', 'evidence.destroy', 'remediation.plan',
            'remediation.start', 'remediation.submit', 'remediation.verify', 'remediation.reopen',
            'reports.analytics.print', 'reports.analytics.csv', 'reports.csv'];
        $sensitiveSeen = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName() ?? $route->uri();
            $middleware = $route->gatherMiddleware();
            if (isset($public[$route->uri()])) {
                $this->assertEmpty(array_diff($route->methods(), $public[$route->uri()]), $name);
                if ($route->uri() === 'login' || str_starts_with($route->uri(), 'mfa/')) {
                    $this->assertContains('guest', $middleware, $name);
                    if (str_starts_with($route->uri(), 'mfa/')) {
                        $this->assertContains(PrivateWorkspaceResponse::class, $middleware, $name);
                    }
                }
                continue;
            }
            $this->assertContains('auth', $middleware, $name);
            if ($name === 'logout') {
                continue;
            }
            $this->assertContains(EnsureVerifiedSession::class, $middleware, $name);
            $this->assertContains(PrivateWorkspaceResponse::class, $middleware, $name);
            if (in_array($name, ['mfa.stepup', 'mfa.reverify'], true)) {
                continue;
            }
            $this->assertContains('can:workspace.view', $middleware, $name);
            if (in_array($name, $stepUp, true)) {
                $this->assertContains(RequireRecentFactor::class, $middleware, $name);
                $sensitiveSeen[] = $name;
            }
        }
        $this->assertEqualsCanonicalizing($stepUp, $sensitiveSeen);
    }

    public function test_cross_module_journey_from_real_login_to_evidence_score_gap_monitor_and_report(): void
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Evaluation institution A', 'institution_type' => 'Bank']);
        $foreign = Institution::create(['name' => 'Evaluation institution B', 'institution_type' => 'Bank']);
        $password = bin2hex(random_bytes(20));
        $assessor = $this->enrolled(User::factory()->create(['role' => 'assessor', 'password' => $password]));
        $reviewer = $this->enrolled(User::factory()->create(['role' => 'reviewer']));
        $outsider = $this->enrolled(User::factory()->create(['role' => 'reviewer']));
        $assessor->institutions()->attach($bank->id);
        $reviewer->institutions()->attach($bank->id);
        $outsider->institutions()->attach($foreign->id);

        $this->post(route('login.store'), ['email' => $assessor->email, 'password' => $password])
            ->assertRedirect(route('mfa.challenge'));
        $this->assertGuest();
        $this->getJson(route('dashboard'))->assertUnauthorized();
        $this->post(route('mfa.verify'), ['method' => 'totp', 'code' => $this->currentCode($assessor)])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($assessor);
        $this->post(route('assessments.store'), ['institution_id' => $bank->id,
            'title' => 'Evaluation assessment', 'assessment_date' => now()->toDateString(),
            'status' => 'Draft'])->assertRedirect();
        $a = Assessment::sole();
        $controls = $a->catalog()->get();
        $id = $controls[0]->id;
        $gap = $controls[1]->id;
        $this->post(route('evidence.store'), ['assessment_id' => $a->id, 'pci_control_id' => $id,
            'title' => 'Synthetic proof', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('proof.txt', 'Evaluation proof bytes')])
            ->assertRedirect(route('evidence.index'));
        $evidence = Evidence::sole();
        $this->assertSame('pending', $evidence->scan_status);
        // Mock scanner verdict only; run the actual quarantine->scan->review workflow.
        $this->mock(EvidenceScanner::class)->shouldReceive('scan')->once()
            ->with('Evaluation proof bytes')->andReturn('clean');
        $this->artisan('pci-lite:evidence', ['id' => (string) $evidence->id, 'action' => 'scan'])
            ->expectsConfirmation("Confirm scan for evidence #{$evidence->id}?", 'yes')->assertSuccessful();
        $this->actingAsVerified($outsider)->getJson(route('evidence.download', $evidence))->assertNotFound();
        $this->actingAsVerified($reviewer)->post(route('evidence.review', $evidence))->assertRedirect();
        $this->assertTrue((bool) $evidence->fresh()->validated);
        $this->actingAsVerified($assessor)->postJson(route('assessments.results', $a), [
            'revision' => 0, 'statuses' => [$id => 'Compliant', $gap => 'Non-compliant'],
            'notes' => [$id => 'Reviewed proof', $gap => 'Synthetic configuration gap'],
            'remediation_owner' => [$gap => 'Evaluation team'],
            'remediation_due_on' => [$gap => now()->subDay()->toDateString()],
            'remediation_action' => [$gap => 'Review configuration'],
        ])->assertRedirect();
        $score = app(ComplianceScoringService::class)->calculate($a->fresh());
        $this->assertSame(2, $score['score']);
        $this->assertSame(5, $score['coverage']);
        $this->assertSame(1, $score['gaps']);
        $this->assertSame(34, $score['not_assessed']);
        $this->assertSame(1, $a->remediationTasks()->count());
        $this->postJson(route('assessments.results', $a), ['revision' => 0,
            'statuses' => [$id => 'Not assessed']])->assertStatus(409);
        $this->assertSame(1, $a->fresh()->result_revision);
        $this->artisan('pci-lite:monitor')->assertSuccessful();
        $this->assertDatabaseHas('monitoring_status', ['institution_id' => $bank->id]);
        $this->assertDatabaseHas('monitoring_alerts', ['institution_id' => $bank->id, 'resolved_at' => null]);
        $this->actingAsVerified($reviewer)->get(route('reports.summary', $a))->assertOk();
        $report = $this->get(route('reports.csv', $a))->assertOk();
        $this->assertStringContainsString('no-store', $report->headers->get('Cache-Control'));
        $this->assertStringContainsString('Reviewed proof', $report->streamedContent());
        $this->actingAsVerified($outsider)->getJson(route('reports.csv', $a))->assertNotFound();
        foreach (['assessments.store', 'evidence.store', 'evidence.review', 'assessments.results'] as $event) {
            $this->assertDatabaseHas('security_audit_logs', ['event' => $event, 'institution_id' => $bank->id, 'outcome' => 'success']);
        }
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'reports.csv', 'outcome' => 'denied']);
        $this->assertSame(1, DB::table('assessments')->count());
    }
}

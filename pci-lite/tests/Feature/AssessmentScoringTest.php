<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Institution;
use App\Models\PciControl;
use App\Models\User;
use App\Services\ComplianceScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssessmentScoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_an_assessment_initialises_a_result_for_each_control(): void
    {
        $institution = Institution::create(['name' => 'Example Bank', 'institution_type' => 'Bank']);
        $control = PciControl::create([
            'requirement_number' => 1,
            'control_code' => 'R01-D01',
            'title' => 'Illustrative checkpoint',
            'description' => 'Demo control',
            'category' => 'Network security',
        ]);

        $actor = User::factory()->create(['role' => 'assessor']);
        $actor->institutions()->attach($institution->id);
        $response = $this->actingAsVerified($actor)->post(route('assessments.store'), [
            'institution_id' => $institution->id,
            'title' => 'Annual review',
            'assessment_date' => '2026-01-15',
            'status' => 'Draft',
        ]);

        $assessment = Assessment::firstOrFail();
        $response->assertRedirect(route('assessments.show', $assessment));
        $this->assertSame(\App\Compliance\PciLiteFrameworkV1::VERSION, $assessment->framework_version);
        $this->assertSame(36, $assessment->results()->count());
        $this->assertSame(36, $assessment->results()->where('status', 'Not assessed')->count());
        $this->assertDatabaseMissing('assessment_results', ['assessment_id' => $assessment->id, 'pci_control_id' => $control->id]);
    }

    public function test_legacy_demo_score_preserves_historical_formula(): void
    {
        $institution = Institution::create(['name' => 'Example Bank', 'institution_type' => 'Bank']);
        $assessment = Assessment::create([
            'institution_id' => $institution->id,
            'title' => 'Annual review',
            'assessment_date' => '2026-01-15',
            'status' => 'In progress',
        ]);
        $statuses = ['Compliant', 'Partially compliant', 'Non-compliant', 'Not applicable', 'Not assessed'];

        foreach ($statuses as $index => $status) {
            $control = PciControl::create([
                'requirement_number' => $index + 1,
                'control_code' => ($index + 1).'.1',
                'title' => 'Example requirement '.($index + 1),
                'description' => 'Test control',
                'category' => 'Test',
            ]);
            AssessmentResult::create([
                'assessment_id' => $assessment->id,
                'pci_control_id' => $control->id,
                'status' => $status,
            ]);
        }

        $score = app(ComplianceScoringService::class)->calculate($assessment);

        $this->assertSame(50, $score['score']);
        $this->assertSame(3, $score['applicable']);
        $this->assertSame(2, $score['gaps']);
        $this->assertSame(1, $score['not_applicable']);
        $this->assertSame(1, $score['not_assessed']);
    }

    public function test_assessment_results_reject_unknown_statuses(): void
    {
        $institution = Institution::create(['name' => 'Example Bank', 'institution_type' => 'Bank']);
        $assessment = Assessment::create([
            'institution_id' => $institution->id,
            'title' => 'Annual review',
            'assessment_date' => '2026-01-15',
            'status' => 'Draft',
        ]);
        $control = PciControl::create([
            'requirement_number' => 1,
            'control_code' => '1.1',
            'title' => 'Network security',
            'description' => 'Test control',
            'category' => 'Network security',
        ]);

        $actor = User::factory()->create(['role' => 'assessor']);
        $actor->institutions()->attach($institution->id);
        $this->actingAsVerified($actor)->post(route('assessments.results', $assessment), [
            'statuses' => [$control->id => 'Certified'],
        ])->assertSessionHasErrors('statuses.'.$control->id);
    }
}

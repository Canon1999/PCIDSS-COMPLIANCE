<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Institution;
use App\Models\PciControl;
use App\Services\ComplianceScoringService;
use App\Services\SecurityAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AssessmentController extends Controller
{
    public function index(Request $request)
    {
        return view('assessments.index', [
            'assessments' => Assessment::visibleTo($request->user())->with(['institution', 'results'])->latest()->paginate(15),
        ]);
    }

    public function create(Request $request)
    {
        return view('assessments.form', [
            'assessment' => new Assessment(['assessment_date' => now()->toDateString(), 'status' => 'Draft']),
            'institutions' => Institution::visibleTo($request->user())->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'institution_id' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'assessment_date' => ['required', 'date'],
            'status' => ['required', Rule::in(['Draft', 'In progress', 'Completed'])],
            'summary' => ['nullable', 'string'],
        ]);
        // The submitted ID is not proof of membership.
        $institution = Institution::visibleTo($request->user())->findOrFail($data['institution_id']);
        $data['institution_id'] = $institution->getKey();
        $assessment = DB::transaction(function () use ($data, $request) {
            $assessment = Assessment::create($data);
            foreach (PciControl::pluck('id') as $controlId) {
                AssessmentResult::create([
                    'assessment_id' => $assessment->id,
                    'pci_control_id' => $controlId,
                    'status' => 'Not assessed',
                ]);
            }

            app(SecurityAuditLog::class)->web($request, 'assessments.store', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);

            return $assessment;
        });

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment created.');
    }

    public function show(Assessment $assessment, ComplianceScoringService $scoring)
    {
        $assessment->load(['institution', 'evidence.control', 'results.control']);

        return view('assessments.show', [
            'assessment' => $assessment,
            'controls' => PciControl::orderBy('requirement_number')->orderBy('control_code')->get(),
            'results' => $assessment->results->keyBy('pci_control_id'),
            'score' => $scoring->calculate($assessment),
            'statuses' => ComplianceScoringService::STATUSES,
        ]);
    }

    public function edit(Assessment $assessment)
    {
        return view('assessments.form', [
            'assessment' => $assessment,
        ]);
    }

    public function update(Request $request, Assessment $assessment)
    {
        $data = $request->validate([
            'institution_id' => ['sometimes', 'required', 'integer', Rule::in([$assessment->institution_id])],
            'title' => ['required', 'string', 'max:255'],
            'assessment_date' => ['required', 'date'],
            'status' => ['required', Rule::in(['Draft', 'In progress', 'Completed'])],
            'summary' => ['nullable', 'string'],
        ]);
        // A record and its evidence must never be transferred between tenants.
        unset($data['institution_id']);
        DB::transaction(function () use ($data, $request, $assessment) {
            $assessment->update($data);
            app(SecurityAuditLog::class)->web($request, 'assessments.update', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment updated.');
    }

    public function saveResults(Request $request, Assessment $assessment)
    {
        $validated = $request->validate([
            'statuses' => ['required', 'array'],
            'statuses.*' => ['required', Rule::in(ComplianceScoringService::STATUSES)],
            'notes' => ['array'],
            'notes.*' => ['nullable', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($validated, $request, $assessment) {
            foreach ($validated['statuses'] as $controlId => $status) {
                abort_unless(PciControl::whereKey($controlId)->exists(), 422, 'Invalid PCI control.');
                AssessmentResult::updateOrCreate(
                    ['assessment_id' => $assessment->id, 'pci_control_id' => (int) $controlId],
                    ['status' => $status, 'notes' => $validated['notes'][$controlId] ?? null]
                );
            }
            $assessment->update(['status' => 'In progress']);
            app(SecurityAuditLog::class)->web($request, 'assessments.results', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment results saved.');
    }

    public function destroy(Request $request, Assessment $assessment)
    {
        DB::transaction(function () use ($request, $assessment) {
            abort_if($assessment->evidence()->exists(), 409, 'Evidence history must be retained.');
            $assessment->delete();
            app(SecurityAuditLog::class)->web($request, 'assessments.destroy', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.index')->with('success', 'Assessment deleted.');
    }
}

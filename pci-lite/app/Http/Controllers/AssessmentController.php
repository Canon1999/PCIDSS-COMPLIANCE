<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Institution;
use App\Models\PciControl;
use App\Services\ComplianceScoringService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssessmentController extends Controller
{
    public function index()
    {
        return view('assessments.index', [
            'assessments' => Assessment::with(['institution', 'results'])->latest()->paginate(15),
        ]);
    }

    public function create()
    {
        return view('assessments.form', [
            'assessment' => new Assessment(['assessment_date' => now()->toDateString(), 'status' => 'Draft']),
            'institutions' => Institution::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'institution_id' => ['required', 'exists:institutions,id'],
            'title' => ['required', 'string', 'max:255'],
            'assessment_date' => ['required', 'date'],
            'status' => ['required', Rule::in(['Draft', 'In progress', 'Completed'])],
            'summary' => ['nullable', 'string'],
        ]);
        $assessment = Assessment::create($data);
        foreach (PciControl::pluck('id') as $controlId) {
            AssessmentResult::create([
                'assessment_id' => $assessment->id,
                'pci_control_id' => $controlId,
                'status' => 'Not assessed',
            ]);
        }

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
            'institutions' => Institution::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Assessment $assessment)
    {
        $data = $request->validate([
            'institution_id' => ['required', 'exists:institutions,id'],
            'title' => ['required', 'string', 'max:255'],
            'assessment_date' => ['required', 'date'],
            'status' => ['required', Rule::in(['Draft', 'In progress', 'Completed'])],
            'summary' => ['nullable', 'string'],
        ]);
        $assessment->update($data);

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
        foreach ($validated['statuses'] as $controlId => $status) {
            abort_unless(PciControl::whereKey($controlId)->exists(), 422, 'Invalid PCI control.');
            AssessmentResult::updateOrCreate(
                ['assessment_id' => $assessment->id, 'pci_control_id' => (int) $controlId],
                ['status' => $status, 'notes' => $validated['notes'][$controlId] ?? null]
            );
        }
        $assessment->update(['status' => 'In progress']);

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment results saved.');
    }

    public function destroy(Assessment $assessment)
    {
        $assessment->delete();

        return redirect()->route('assessments.index')->with('success', 'Assessment deleted.');
    }
}

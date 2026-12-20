<?php

namespace App\Http\Controllers;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Institution;
use App\Services\ComplianceScoringService;
use App\Services\SecurityAuditLog;
use App\Services\RemediationWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AssessmentController extends Controller
{
    public function index(Request $request, ComplianceScoringService $scoring)
    {
        $assessments = Assessment::visibleTo($request->user())->with(['institution', 'results'])->latest()->paginate(15);
        return view('assessments.index', [
            'assessments' => $assessments,
            'scores' => $assessments->getCollection()->mapWithKeys(fn ($a) => [$a->id => $scoring->calculate($a)]),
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
            'status' => ['required', Rule::in(['Draft', 'In progress'])],
            'summary' => ['nullable', 'string', 'max:5000'],
            'framework_version' => ['prohibited'],
        ]);
        // The submitted ID is not proof of membership.
        $institution = Institution::visibleTo($request->user())->findOrFail($data['institution_id']);
        $data['institution_id'] = $institution->getKey();
        $assessment = DB::transaction(function () use ($data, $request) {
            $assessment = new Assessment($data);
            $assessment->framework_version = PciLiteFrameworkV1::VERSION;
            $assessment->save();
            $ids = $assessment->catalog()->pluck('id');
            abort_unless(app(ComplianceScoringService::class)->catalogValid($assessment), 503, 'Assessment catalog unavailable.');
            foreach ($ids as $controlId) {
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
            'controls' => $assessment->catalog()->get(),
            'results' => $assessment->results->keyBy('pci_control_id'),
            'score' => $scoring->calculate($assessment),
            'statuses' => ComplianceScoringService::STATUSES,
            'tasks' => $assessment->remediationTasks()->get()->keyBy('pci_control_id'),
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
            'summary' => ['nullable', 'string', 'max:5000'],
            'framework_version' => ['prohibited'],
        ]);
        // A record and its evidence must never be transferred between tenants.
        unset($data['institution_id']);
        DB::transaction(function () use ($data, $request, $assessment) {
            $locked = Assessment::visibleTo($request->user())->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            if ($data['status'] === 'Completed' && (! app(ComplianceScoringService::class)->calculate($locked)['complete'] || trim((string) ($data['summary'] ?? '')) === '')) {
                throw ValidationException::withMessages(['status' => 'Document scope, complete all checkpoint decisions, evidence reviews and gap plans before completing the assessment.']);
            }
            $locked->update($data);
            app(SecurityAuditLog::class)->web($request, 'assessments.update', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment updated.');
    }

    public function saveResults(Request $request, Assessment $assessment, ComplianceScoringService $scoring)
    {
        $validated = $request->validate([
            'statuses' => ['required', 'array', 'max:1000'],
            'statuses.*' => ['required', Rule::in(ComplianceScoringService::STATUSES)],
            'notes' => ['array', 'max:1000'],
            'notes.*' => ['nullable', 'string', 'max:1000'],
            'remediation_owner' => ['array', 'max:1000'],
            'remediation_owner.*' => ['nullable', 'string', 'max:120'],
            'remediation_due_on' => ['array', 'max:1000'],
            'remediation_due_on.*' => ['nullable', 'date_format:Y-m-d'],
            'remediation_action' => ['array', 'max:1000'],
            'remediation_action.*' => ['nullable', 'string', 'max:1000'],
            'revision' => ['nullable', 'integer', 'min:0'],
            'assessed_by' => ['prohibited'], 'assessed_at' => ['prohibited'], 'framework_version' => ['prohibited'],
        ]);
        DB::transaction(function () use ($validated, $request, $assessment, $scoring) {
            $locked = Assessment::visibleTo($request->user())->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            if ($locked->isVersioned()) {
                abort_unless($scoring->catalogValid($locked), 503, 'Assessment catalog unavailable.');
                abort_unless(isset($validated['revision']) && (int) $validated['revision'] === (int) $locked->result_revision,
                    409, 'Assessment changed; reload before saving results.');
            }
            $controls = $locked->catalog()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $counts = $scoring->evidenceCounts($locked);
            $changes = [];
            foreach ($validated['statuses'] as $controlId => $status) {
                $id = filter_var($controlId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                abort_unless($id !== false && in_array($id, $controls, true), 422, 'Invalid control for assessment framework.');
                $notes = trim((string) ($validated['notes'][$controlId] ?? ''));
                $gap = in_array($status, ['Partially compliant', 'Non-compliant'], true);
                $owner = $gap ? trim((string) ($validated['remediation_owner'][$controlId] ?? '')) : null;
                $due = $gap ? ($validated['remediation_due_on'][$controlId] ?? null) : null;
                $action = $gap ? trim((string) ($validated['remediation_action'][$controlId] ?? '')) : null;
                if ($locked->isVersioned() && $status !== 'Not assessed') {
                    if ($notes === '') {
                        throw ValidationException::withMessages(["notes.{$id}" => 'Explain the assessment decision.']);
                    }
                    if (in_array($status, ['Compliant', 'Not applicable'], true) && ! $counts->get($id)) {
                        throw ValidationException::withMessages(["statuses.{$id}" => 'Independent review of clean, active evidence linked to this checkpoint is required.']);
                    }
                    if ($gap && ($owner === '' || $due === null || $action === '')) {
                        throw ValidationException::withMessages(["remediation_action.{$id}" => 'Specify a remediation action, owner and due date.']);
                    }
                }
                $changes[$id] = ['status' => $status, 'notes' => $notes === '' ? null : $notes,
                    'remediation_owner' => $owner, 'remediation_due_on' => $due, 'remediation_action' => $action];
            }
            if ($locked->isVersioned()) {
                foreach ($changes as $id => $fields) {
                    app(RemediationWorkflow::class)->checkDecision($locked, $id, $fields);
                }
            }
            foreach ($changes as $id => $fields) {
                $result = AssessmentResult::firstOrNew(['assessment_id' => $locked->id, 'pci_control_id' => $id]);
                $result->fill($fields);
                if ($result->isDirty() || ! $result->exists) {
                    $result->assessed_by = $request->user()->id;
                    $result->assessed_at = now();
                    $result->save();
                }
                if ($locked->isVersioned()) {
                    app(RemediationWorkflow::class)->syncGap($request, $locked, $result);
                }
            }
            $locked->status = 'In progress';
            if ($locked->isVersioned()) {
                $locked->result_revision++;
            }
            $locked->save();
            app(SecurityAuditLog::class)->web($request, 'assessments.results', resourceType: 'assessment',
                resourceId: $locked->id, institutionId: $locked->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.show', $assessment)->with('success', 'Assessment results saved.');
    }

    public function destroy(Request $request, Assessment $assessment)
    {
        DB::transaction(function () use ($request, $assessment) {
            abort_if($assessment->evidence()->exists(), 409, 'Evidence history must be retained.');
            abort_if($assessment->remediationTasks()->exists(), 409, 'Remediation history must be retained.');
            $assessment->delete();
            app(SecurityAuditLog::class)->web($request, 'assessments.destroy', resourceType: 'assessment',
                resourceId: $assessment->id, institutionId: $assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('assessments.index')->with('success', 'Assessment deleted.');
    }
}

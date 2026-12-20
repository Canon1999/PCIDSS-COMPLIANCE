<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\PciControl;
use App\Services\SecurityAuditLog;
use App\Services\EvidenceVault;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EvidenceController extends Controller
{
    public function index(Request $request)
    {
        return view('evidence.index', [
            'evidence' => Evidence::visibleTo($request->user())->with(['assessment.institution', 'control', 'successor'])->latest()->paginate(15),
        ]);
    }

    public function create(Request $request)
    {
        $previous = null;
        if ($request->filled('previous_evidence_id')) {
            $id = filter_var($request->query('previous_evidence_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($id === false, 404);
            $previous = Evidence::visibleTo($request->user())->findOrFail($id);
            abort_if($previous->successor()->exists(), 409, 'Upload from the latest version.');
        }
        return view('evidence.form', [
            'previous' => $previous,
            'evidence' => new Evidence,
            'assessments' => Assessment::visibleTo($request->user())->with('institution')->latest()->get(),
            'controls' => PciControl::orderBy('framework_version')->orderBy('control_code')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'assessment_id' => ['required', 'integer', 'min:1'],
            'pci_control_id' => ['nullable', 'exists:pci_controls,id'],
            'title' => ['required', 'string', 'max:255'],
            'evidence_type' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:10240', 'extensions:pdf,png,jpg,jpeg,txt'],
            'previous_evidence_id' => ['nullable', 'integer', 'min:1'],
            ...array_fill_keys(['scan_status', 'scanned_at', 'file_path', 'file_name', 'sha256', 'byte_size',
                'content_type', 'version_number', 'retired_at', 'retired_by', 'retain_until', 'retention_hold',
                'purge_requested_at', 'purged_at'], ['prohibited']),
            'validated' => ['prohibited'],
            'uploaded_by' => ['prohibited'],
            'reviewed_by' => ['prohibited'],
            'reviewed_at' => ['prohibited'],
        ]);
        // Resolve ownership before writing a file to disk.
        $assessment = Assessment::visibleTo($request->user())->findOrFail($data['assessment_id']);
        if (! empty($data['pci_control_id'])) {
            abort_unless($assessment->catalog()->whereKey($data['pci_control_id'])->exists(), 422, 'Control does not belong to this assessment framework.');
        }
        $previous = null;
        if (! empty($data['previous_evidence_id'])) {
            $previous = Evidence::visibleTo($request->user())->findOrFail($data['previous_evidence_id']);
            abort_unless((int) $previous->assessment_id === (int) $assessment->id
                && (int) $previous->pci_control_id === (int) ($data['pci_control_id'] ?? null), 422, 'Version must remain with the same assessment and control.');
            abort_if($previous->successor()->exists(), 409, 'Upload from the latest version.');
        }
        $vault = app(EvidenceVault::class);
        [$bytes, $mime, $filename] = $vault->validate($request->file('file'));
        $path = $vault->store($bytes);
        $evidence = new Evidence([
            'assessment_id' => $assessment->getKey(),
            'pci_control_id' => $data['pci_control_id'] ?? null,
            'title' => $data['title'],
            'evidence_type' => $data['evidence_type'],
            'file_name' => $filename,
            'file_path' => $path,
        ]);
        $evidence->forceFill([
            'validated' => false, 'uploaded_by' => $request->user()->id,
            'scan_status' => 'pending', 'sha256' => hash('sha256', $bytes),
            'byte_size' => strlen($bytes), 'content_type' => $mime,
            'previous_evidence_id' => $previous?->id,
            'version_number' => ($previous?->version_number ?? 0) + 1,
            'retain_until' => now()->addDays(max(1, min(3650, config('evidence.retention_days')))),
        ]);
        try {
            DB::transaction(function () use ($evidence, $request, $assessment, $previous) {
                if ($previous) {
                    $locked = Evidence::visibleTo($request->user())->whereKey($previous->id)->lockForUpdate()->firstOrFail();
                    abort_if($locked->successor()->exists(), 409, 'Upload from the latest version.');
                }
                $evidence->save();
                app(SecurityAuditLog::class)->web($request, 'evidence.store', resourceType: 'evidence',
                    resourceId: $evidence->id, institutionId: $assessment->institution_id, httpStatus: 302);
            });
        } catch (Throwable $exception) {
            // Database rollback cannot undo filesystem IO.
            try {
                if (! Storage::disk('local')->delete($path)) {
                    Log::error('PCI-Lite orphan evidence cleanup failed.');
                }
            } catch (Throwable) {
                Log::error('PCI-Lite orphan evidence cleanup failed.');
            }
            throw $exception;
        }

        return redirect()->route('evidence.index')->with('success', 'Evidence quarantined pending malware scan.');
    }

    public function download(Request $request, Evidence $evidence)
    {
        abort_unless($evidence->available(), 403, 'Evidence is quarantined or unavailable.');
        $bytes = $this->verifiedBytes($request, $evidence);
        $ext = app(EvidenceVault::class)->extension($evidence);
        return response()->streamDownload(fn () => print($bytes), "evidence-{$evidence->id}-v{$evidence->version_number}.{$ext}", [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function verifiedBytes(Request $request, Evidence $evidence): string
    {
        try {
            return app(EvidenceVault::class)->read($evidence);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 409) {
                DB::transaction(function () use ($request, $evidence) {
                    Evidence::whereKey($evidence->id)->update(['scan_status' => 'integrity_failed']);
                    app(SecurityAuditLog::class)->web($request, 'evidence.integrity_failed', resourceType: 'evidence',
                        resourceId: $evidence->id, institutionId: $evidence->assessment->institution_id,
                        outcome: 'denied', httpStatus: 409);
                });
            }
            throw $exception;
        }
    }

    public function review(Request $request, Evidence $evidence)
    {
        // The route gate checks role and object; conditional update also protects
        // against a concurrent review overwriting the first reviewer.
        $this->verifiedBytes($request, $evidence);
        $reviewer = $request->user()->getKey();
        DB::transaction(function () use ($request, $evidence, $reviewer) {
            $updated = Evidence::visibleTo($request->user())->whereKey($evidence->getKey())
                ->where('scan_status', 'clean')->whereNull('retired_at')->whereNull('purged_at')
                ->where('sha256', $evidence->sha256)->whereNotNull('uploaded_by')
                ->where('uploaded_by', '!=', $reviewer)
                ->whereNull('reviewed_at')
                ->update([
                    'validated' => true,
                    'reviewed_by' => $reviewer,
                    'reviewed_at' => now(),
                ]);
            abort_unless($updated === 1, 409, 'Evidence is no longer eligible for review.');
            app(SecurityAuditLog::class)->web($request, 'evidence.review', resourceType: 'evidence',
                resourceId: $evidence->id, institutionId: $evidence->assessment->institution_id, httpStatus: 302);
        });

        return redirect()->route('evidence.index')->with('success', 'Evidence marked as reviewed.');
    }

    public function destroy(Request $request, Evidence $evidence)
    {
        $institutionId = $evidence->assessment->institution_id;
        DB::transaction(function () use ($request, $evidence, $institutionId) {
            $updated = Evidence::whereKey($evidence->id)->whereNull('retired_at')
                ->update(['retired_at' => now(), 'retired_by' => $request->user()->id]);
            abort_unless($updated === 1, 409, 'Already retired.');
            app(SecurityAuditLog::class)->web($request, 'evidence.destroy', resourceType: 'evidence',
                resourceId: $evidence->id, institutionId: $institutionId, httpStatus: 302);
        });
        return redirect()->route('evidence.index')->with('success', 'Evidence retired; history retained.');
    }
}

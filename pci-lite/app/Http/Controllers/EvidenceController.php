<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\PciControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EvidenceController extends Controller
{
    public function index()
    {
        return view('evidence.index', [
            'evidence' => Evidence::with(['assessment.institution', 'control'])->latest()->paginate(15),
        ]);
    }

    public function create()
    {
        return view('evidence.form', [
            'evidence' => new Evidence,
            'assessments' => Assessment::with('institution')->latest()->get(),
            'controls' => PciControl::orderBy('control_code')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'assessment_id' => ['required', 'exists:assessments,id'],
            'pci_control_id' => ['nullable', 'exists:pci_controls,id'],
            'title' => ['required', 'string', 'max:255'],
            'evidence_type' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,png,jpg,jpeg,xlsx,doc,docx,txt'],
            'validated' => ['prohibited'],
            'uploaded_by' => ['prohibited'],
            'reviewed_by' => ['prohibited'],
            'reviewed_at' => ['prohibited'],
        ]);
        $file = $request->file('file');
        $path = $file->store('evidence', 'local');
        abort_if($path === false, 500, 'Evidence storage failed.');
        $evidence = new Evidence([
            'assessment_id' => $data['assessment_id'],
            'pci_control_id' => $data['pci_control_id'] ?? null,
            'title' => $data['title'],
            'evidence_type' => $data['evidence_type'],
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
        ]);
        $evidence->validated = false;
        $evidence->uploaded_by = $request->user()->getKey();
        $evidence->save();

        return redirect()->route('evidence.index')->with('success', 'Evidence uploaded.');
    }

    public function download(Evidence $evidence)
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->file_path), 404);

        // Use the generated storage filename rather than untrusted client headers.
        return $disk->download($evidence->file_path, basename($evidence->file_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function review(Request $request, Evidence $evidence)
    {
        // The route gate checks role and object; conditional update also protects
        // against a concurrent review overwriting the first reviewer.
        abort_unless(Storage::disk('local')->exists($evidence->file_path), 404);
        $reviewer = $request->user()->getKey();
        $updated = Evidence::whereKey($evidence->getKey())
            ->whereNotNull('uploaded_by')
            ->where('uploaded_by', '!=', $reviewer)
            ->whereNull('reviewed_at')
            ->update([
                'validated' => true,
                'reviewed_by' => $reviewer,
                'reviewed_at' => now(),
            ]);
        abort_unless($updated === 1, 409, 'Evidence is no longer eligible for review.');

        return redirect()->route('evidence.index')->with('success', 'Evidence marked as reviewed.');
    }

    public function destroy(Evidence $evidence)
    {
        Storage::disk('local')->delete($evidence->file_path);
        $evidence->delete();

        return redirect()->route('evidence.index')->with('success', 'Evidence deleted.');
    }
}

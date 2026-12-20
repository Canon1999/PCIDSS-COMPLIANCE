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
            'validated' => ['nullable', 'boolean'],
        ]);
        $file = $request->file('file');
        $path = $file->store('evidence', 'local');
        Evidence::create([
            'assessment_id' => $data['assessment_id'],
            'pci_control_id' => $data['pci_control_id'] ?? null,
            'title' => $data['title'],
            'evidence_type' => $data['evidence_type'],
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'validated' => $request->boolean('validated'),
        ]);

        return redirect()->route('evidence.index')->with('success', 'Evidence uploaded.');
    }

    public function destroy(Evidence $evidence)
    {
        Storage::disk('local')->delete($evidence->file_path);
        $evidence->delete();

        return redirect()->route('evidence.index')->with('success', 'Evidence deleted.');
    }
}

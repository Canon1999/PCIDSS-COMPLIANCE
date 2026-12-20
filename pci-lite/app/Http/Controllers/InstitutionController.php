<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use Illuminate\Http\Request;

class InstitutionController extends Controller
{
    public function index()
    {
        return view('institutions.index', ['institutions' => Institution::withCount('assessments')->latest()->paginate(15)]);
    }

    public function create()
    {
        return view('institutions.form', ['institution' => new Institution]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'institution_type' => ['required', 'string', 'max:255'],
            'status' => ['required', 'in:Active,Inactive'],
            'notes' => ['nullable', 'string'],
        ]);
        Institution::create($data);

        return redirect()->route('institutions.index')->with('success', 'Institution created.');
    }

    public function edit(Institution $institution)
    {
        return view('institutions.form', compact('institution'));
    }

    public function update(Request $request, Institution $institution)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'institution_type' => ['required', 'string', 'max:255'],
            'status' => ['required', 'in:Active,Inactive'],
            'notes' => ['nullable', 'string'],
        ]);
        $institution->update($data);

        return redirect()->route('institutions.index')->with('success', 'Institution updated.');
    }

    public function destroy(Institution $institution)
    {
        $institution->delete();

        return redirect()->route('institutions.index')->with('success', 'Institution deleted.');
    }
}

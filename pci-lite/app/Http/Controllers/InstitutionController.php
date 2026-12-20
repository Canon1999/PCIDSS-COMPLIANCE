<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstitutionController extends Controller
{
    public function index(Request $request)
    {
        return view('institutions.index', ['institutions' => Institution::visibleTo($request->user())->withCount('assessments')->latest()->paginate(15)]);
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
        DB::transaction(function () use ($data, $request) {
            $institution = Institution::create($data);
            // Only the creating administrator becomes a member automatically.
            $institution->members()->attach($request->user()->getKey());
        });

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

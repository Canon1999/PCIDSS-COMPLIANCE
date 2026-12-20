@extends('layouts.app')
@section('title', $assessment->exists ? 'Edit assessment' : 'New assessment')
@section('content')
<div class="topbar"><div><div class="eyebrow"><a href="{{ route('assessments.index') }}">Assessments</a> / Manage</div><h1 class="title">{{ $assessment->exists ? 'Edit assessment' : 'New assessment' }}</h1></div></div>
<form class="card form-card" method="post" action="{{ $assessment->exists ? route('assessments.update', $assessment) : route('assessments.store') }}">
    @csrf @if($assessment->exists) @method('put') @endif
    @if($assessment->exists)
        <div class="field"><label>Institution (fixed)</label><p>{{ $assessment->institution->name }}</p></div>
    @else
    <div class="field"><label for="institution_id">Institution</label><select id="institution_id" name="institution_id" required><option value="">Select an institution</option>@foreach($institutions as $institution)<option value="{{ $institution->id }}" @selected(old('institution_id', $assessment->institution_id) == $institution->id)>{{ $institution->name }}</option>@endforeach</select></div>
    @endif
    <p class="subtle">{{ $assessment->exists ? $assessment->framework_version : 'PCI-Lite v1 checklist aligned to PCI DSS v4.0.1' }}. Internal readiness only, not a complete PCI DSS assessment instrument. Completion requires all decisions documented and gap plans recorded.</p>
    <div class="field"><label for="title">Assessment name</label><input id="title" name="title" required value="{{ old('title', $assessment->title) }}"></div>
    <div class="form-grid"><div class="field"><label for="assessment_date">Assessment date</label><input id="assessment_date" type="date" name="assessment_date" required value="{{ old('assessment_date', $assessment->assessment_date?->format('Y-m-d')) }}"></div>
    <div class="field"><label for="status">Status</label><select id="status" name="status">@foreach($assessment->exists && $assessment->isVersioned() ? ['Draft','In progress','Completed'] : ['Draft','In progress'] as $status)<option @selected(old('status', $assessment->status) === $status)>{{ $status }}</option>@endforeach</select></div></div>
    <div class="field"><label for="summary">Scope and notes</label><textarea id="summary" name="summary">{{ old('summary', $assessment->summary) }}</textarea></div>
    <button class="button">Save assessment</button> <a class="button secondary" href="{{ route('assessments.index') }}">Cancel</a>
</form>
@endsection

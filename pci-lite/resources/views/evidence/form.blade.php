@extends('layouts.app')
@section('title', 'Upload evidence')
@section('content')
<div class="topbar"><div><div class="eyebrow"><a href="{{ route('evidence.index') }}">Evidence library</a> / Add file</div><h1 class="title">Upload evidence</h1></div></div>
<form class="card form-card" method="post" enctype="multipart/form-data" action="{{ route('evidence.store') }}">
    @csrf
    @if($previous)
    <p>New version of {{ $previous->title }} (v{{ $previous->version_number }}). Prior versions stay in the history.</p>
    <input type="hidden" name="previous_evidence_id" value="{{ $previous->id }}">
    <input type="hidden" name="assessment_id" value="{{ $previous->assessment_id }}">
    <input type="hidden" name="pci_control_id" value="{{ $previous->pci_control_id }}">
    @else
    <div class="field"><label for="assessment_id">Assessment</label><select id="assessment_id" name="assessment_id" required>@foreach($assessments as $assessment)<option value="{{ $assessment->id }}" @selected(old('assessment_id', request('assessment_id')) == $assessment->id)>{{ $assessment->institution->name }} — {{ $assessment->title }} ({{ $assessment->framework_version }})</option>@endforeach</select></div>
    <div class="field"><label for="pci_control_id">Related control (optional; match assessment framework)</label><select id="pci_control_id" name="pci_control_id"><option value="">General assessment evidence</option>@foreach($controls as $control)<option value="{{ $control->id }}" @selected(old('pci_control_id') == $control->id)>{{ $control->control_code }} — {{ $control->title }} ({{ $control->framework_version }})</option>@endforeach</select></div>
    @endif
    <div class="form-grid"><div class="field"><label for="title">Evidence title</label><input id="title" name="title" required value="{{ old('title', $previous?->title) }}"></div><div class="field"><label for="evidence_type">Document type</label><input id="evidence_type" name="evidence_type" required value="{{ old('evidence_type', $previous?->evidence_type ?? 'Document') }}"></div></div>
    <div class="field"><label for="file">File (PDF, PNG, JPEG or UTF-8 text; max 10 MB)</label><input id="file" type="file" name="file" required accept=".pdf,.png,.jpg,.jpeg,.txt"></div>
    <p class="subtle">Uploads stay quarantined until a trusted malware scan succeeds. Do not upload card numbers, authentication data or secrets. A different authorized reviewer must approve each version.</p>
    <button class="button">Upload evidence</button> <a class="button secondary" href="{{ route('evidence.index') }}">Cancel</a>
</form>
@endsection

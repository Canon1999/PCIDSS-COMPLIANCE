@extends('layouts.app')
@section('title', 'Upload evidence')
@section('content')
<div class="topbar"><div><div class="eyebrow"><a href="{{ route('evidence.index') }}">Evidence library</a> / Add file</div><h1 class="title">Upload evidence</h1></div></div>
<form class="card form-card" method="post" enctype="multipart/form-data" action="{{ route('evidence.store') }}">
    @csrf
    <div class="field"><label for="assessment_id">Assessment</label><select id="assessment_id" name="assessment_id" required>@foreach($assessments as $assessment)<option value="{{ $assessment->id }}" @selected(old('assessment_id', request('assessment_id')) == $assessment->id)>{{ $assessment->institution->name }} — {{ $assessment->title }}</option>@endforeach</select></div>
    <div class="field"><label for="pci_control_id">Related control (optional)</label><select id="pci_control_id" name="pci_control_id"><option value="">General assessment evidence</option>@foreach($controls as $control)<option value="{{ $control->id }}" @selected(old('pci_control_id') == $control->id)>{{ $control->control_code }} — {{ $control->title }}</option>@endforeach</select></div>
    <div class="form-grid"><div class="field"><label for="title">Evidence title</label><input id="title" name="title" required value="{{ old('title') }}"></div><div class="field"><label for="evidence_type">Document type</label><input id="evidence_type" name="evidence_type" required value="{{ old('evidence_type', 'Document') }}"></div></div>
    <div class="field"><label for="file">File (PDF, image, spreadsheet, Word or text; max 10 MB)</label><input id="file" type="file" name="file" required accept=".pdf,.png,.jpg,.jpeg,.xlsx,.doc,.docx,.txt"></div>
    <div class="field"><label><input type="checkbox" name="validated" value="1" @checked(old('validated'))> Mark as reviewed</label></div>
    <button class="button">Upload evidence</button> <a class="button secondary" href="{{ route('evidence.index') }}">Cancel</a>
</form>
@endsection

@extends('layouts.app')
@section('title', $institution->exists ? 'Edit institution' : 'Add institution')
@section('content')
<div class="topbar"><div><div class="eyebrow"><a href="{{ route('institutions.index') }}">Institutions</a> / Manage</div><h1 class="title">{{ $institution->exists ? 'Edit institution' : 'Add institution' }}</h1></div></div>
<form class="card form-card" method="post" action="{{ $institution->exists ? route('institutions.update', $institution) : route('institutions.store') }}">
    @csrf @if($institution->exists) @method('put') @endif
    <div class="field"><label for="name">Institution name</label><input id="name" name="name" required value="{{ old('name', $institution->name) }}"></div>
    <div class="form-grid"><div class="field"><label for="institution_type">Type</label><input id="institution_type" name="institution_type" required value="{{ old('institution_type', $institution->institution_type) }}" placeholder="Commercial Bank"></div>
    <div class="field"><label for="status">Status</label><select id="status" name="status"><option @selected(old('status', $institution->status ?? 'Active') === 'Active')>Active</option><option @selected(old('status', $institution->status) === 'Inactive')>Inactive</option></select></div></div>
    <div class="field"><label for="notes">Notes</label><textarea id="notes" name="notes">{{ old('notes', $institution->notes) }}</textarea></div>
    <button class="button">Save institution</button> <a class="button secondary" href="{{ route('institutions.index') }}">Cancel</a>
</form>
@endsection

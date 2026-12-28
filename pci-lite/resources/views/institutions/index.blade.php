@extends('layouts.app')
@section('title', 'Institutions')
@section('content')
<div class="topbar"><div><div class="eyebrow">WORKSPACE</div><h1 class="title">Institutions</h1></div>@can('institutions.manage') <a class="button" href="{{ route('institutions.create') }}">＋ Add institution</a> @endcan</div>
<section class="card"><table><thead><tr><th>Name</th><th>Type</th><th>Assessments</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($institutions as $institution)
<tr><td><strong>{{ $institution->name }}</strong></td><td>{{ $institution->institution_type }}</td><td>{{ $institution->assessments_count }}</td><td><span class="badge {{ $institution->status === 'Active' ? 'good' : '' }}">{{ $institution->status }}</span></td><td>@can('institutions.manage') <a href="{{ route('institutions.edit', $institution) }}">Edit</a> · <a href="{{ route('admin.access.index', $institution) }}">Members</a> @endcan</td></tr>
@empty<tr><td colspan="5" class="muted">No institutions have been added.</td></tr>@endforelse
</tbody></table>{{ $institutions->links() }}</section>
@endsection

@extends('layouts.app')
@section('title', 'Evidence library')
@section('content')
<div class="topbar"><div><div class="eyebrow">AUDIT DOCUMENTATION</div><h1 class="title">Evidence library</h1></div><a class="button" href="{{ route('evidence.create') }}">＋ Upload evidence</a></div>
<section class="card"><table><thead><tr><th>Evidence</th><th>Assessment</th><th>Control</th><th>Type</th><th>Reviewed</th></tr></thead><tbody>
@forelse($evidence as $item)
<tr><td><strong>{{ $item->title }}</strong><div class="muted">{{ $item->file_name }}</div></td><td>{{ $item->assessment->title }}</td><td>{{ $item->control?->control_code ?? 'General' }}</td><td>{{ $item->evidence_type }}</td><td><span class="badge {{ $item->validated ? 'good' : 'warn' }}">{{ $item->validated ? 'Reviewed' : 'Pending review' }}</span></td></tr>
@empty<tr><td colspan="5" class="muted">No evidence uploaded yet.</td></tr>@endforelse
</tbody></table>{{ $evidence->links() }}</section>
@endsection

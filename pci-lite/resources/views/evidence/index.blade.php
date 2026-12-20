@extends('layouts.app')
@section('title', 'Evidence library')
@section('content')
<div class="topbar"><div><div class="eyebrow">AUDIT DOCUMENTATION</div><h1 class="title">Evidence library</h1></div>@can('evidence.upload') <a class="button" href="{{ route('evidence.create') }}">＋ Upload evidence</a> @endcan</div>
<section class="card"><table><thead><tr><th>Evidence</th><th>Assessment</th><th>Control</th><th>Type</th><th>Reviewed</th><th>Actions</th></tr></thead><tbody>
@forelse($evidence as $item)
<tr><td><strong>{{ $item->title }}</strong><div class="muted">{{ $item->file_name }}</div></td><td>{{ $item->assessment->title }}</td><td>{{ $item->control?->control_code ?? 'General' }}</td><td>{{ $item->evidence_type }}</td><td>@if($item->uploaded_by === null)
    <span class="badge warn">Legacy — re-upload required</span>
@elseif($item->validated && $item->reviewed_at && $item->reviewed_by)
    <span class="badge good">Reviewed</span><div class="muted">{{ $item->reviewed_at->format('M j, Y') }}</div>
@else
    <span class="badge warn">Pending review</span>
@endif
</td><td>
    @can('evidence.download')
        <a href="{{ route('evidence.download', $item) }}">Download</a>
    @endcan
    @can('evidence.review', $item)
        <form method="post" action="{{ route('evidence.review', $item) }}" style="margin-top:8px">
            @csrf <button class="button secondary" type="submit">Mark reviewed</button>
        </form>
    @endcan
</td></tr>
@empty<tr><td colspan="6" class="muted">No evidence uploaded yet.</td></tr>@endforelse
</tbody></table>{{ $evidence->links() }}</section>
@endsection

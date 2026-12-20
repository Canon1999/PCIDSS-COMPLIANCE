@extends('layouts.app')
@section('title', 'Evidence library')
@section('content')
<div class="topbar"><div><div class="eyebrow">AUDIT DOCUMENTATION</div><h1 class="title">Evidence library</h1></div>@can('evidence.upload') <a class="button" href="{{ route('evidence.create') }}">＋ Upload evidence</a> @endcan</div>
<section class="card"><table><thead><tr><th>Evidence</th><th>Assessment</th><th>Control</th><th>Type</th><th>Security / review</th><th>Actions</th></tr></thead><tbody>
@forelse($evidence as $item)
<tr><td><strong>{{ $item->title }} · v{{ $item->version_number }}</strong><div class="muted">{{ $item->file_name }} · #{{ $item->id }}</div></td><td>{{ $item->assessment->title }}</td><td>{{ $item->control?->control_code ?? 'General' }}</td><td>{{ $item->evidence_type }}</td><td>@if($item->purged_at)
    <span class="badge warn">Purged — metadata retained</span>
@elseif($item->retired_at)
    <span class="badge warn">Retired</span>
@elseif($item->scan_status === 'legacy' || $item->uploaded_by === null)
    <span class="badge warn">Legacy — re-upload required</span>
@elseif(!$item->available())
    <span class="badge warn">{{ ucfirst(str_replace('_', ' ', $item->scan_status)) }} — quarantined</span>
@elseif($item->validated && $item->reviewed_at && $item->reviewed_by)
    <span class="badge good">Reviewed</span><div class="muted">{{ $item->reviewed_at->format('M j, Y') }}</div>
@else
    <span class="badge warn">Pending review</span>
@endif
@if($item->retention_hold)<div class="muted">Retention hold</div>@endif
@if($item->retain_until)<div class="muted">Retain until {{ $item->retain_until->format('Y-m-d') }}</div>@endif
</td><td>
    @can('evidence.download')
    @if($item->available())
        <a href="{{ route('evidence.download', $item) }}">Download</a>
    @endif
    @endcan
    @can('evidence.review', $item)
        <form method="post" action="{{ route('evidence.review', $item) }}" style="margin-top:8px">
            @csrf <button class="button secondary" type="submit">Mark reviewed</button>
        </form>
    @endcan
    @can('evidence.upload')
        @unless($item->successor)<div><a href="{{ route('evidence.create', ['previous_evidence_id' => $item->id]) }}">Upload new version</a></div>@endunless
    @endcan
    @can('evidence.delete')
        @unless($item->retired_at)
        <form method="post" action="{{ route('evidence.destroy', $item) }}">@csrf @method('DELETE')
            <button class="button secondary" type="submit">Retire</button>
        </form>
        @endunless
    @endcan
</td></tr>
@empty<tr><td colspan="6" class="muted">No evidence uploaded yet.</td></tr>@endforelse
</tbody></table>{{ $evidence->links() }}</section>
@endsection

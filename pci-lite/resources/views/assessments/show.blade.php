@extends('layouts.app')
@section('title', $assessment->title)
@section('content')
<div class="topbar"><div><div class="eyebrow">{{ $assessment->institution->name }} / {{ $assessment->assessment_date->format('M j, Y') }}</div><h1 class="title">{{ $assessment->title }}</h1></div><div class="toolbar"><a class="button secondary" href="{{ route('reports.summary', $assessment) }}">View report</a>@can('evidence.upload') <a class="button" href="{{ route('evidence.create', ['assessment_id' => $assessment->id]) }}">＋ Upload evidence</a> @endcan</div></div>
<div class="grid stats">
    <div class="card"><div class="stat-label">Compliance score</div><div class="stat-value">{{ $score['score'] }}%</div><div class="progress"><span style="width:{{ $score['score'] }}%"></span></div></div>
    <div class="card"><div class="stat-label">Compliant</div><div class="stat-value">{{ $score['compliant'] }}</div><div class="stat-note">Controls meeting requirements</div></div>
    <div class="card"><div class="stat-label">Open gaps</div><div class="stat-value">{{ $score['gaps'] }}</div><div class="stat-note">{{ $score['non_compliant'] }} non-compliant · {{ $score['partial'] }} partial</div></div>
    <div class="card"><div class="stat-label">Not assessed</div><div class="stat-value">{{ $score['not_assessed'] }}</div><div class="stat-note">Excluded from score</div></div>
</div>
@can('assessments.write')
<form method="post" action="{{ route('assessments.results', $assessment) }}">
    @csrf
@endcan
<section class="card">
        <div class="section-head"><h2>Control assessment</h2>@can('assessments.write') <button class="button">Save results</button> @endcan</div>
        <p class="subtle">Score = compliant points plus half credit for partial controls, divided by applicable assessed controls. Not applicable and not assessed are excluded.</p>
        @foreach($controls as $control)
            @php($result = $results->get($control->id))
            <div class="control-row">
                <div><strong>{{ $control->control_code }} · {{ $control->title }}</strong><div class="muted">Requirement {{ $control->requirement_number }} — {{ $control->category }}</div></div>
                @can('assessments.write')
                <select name="statuses[{{ $control->id }}]">@foreach($statuses as $status)<option value="{{ $status }}" @selected(($result?->status ?? 'Not assessed') === $status)>{{ $status }}</option>@endforeach</select>
                <input name="notes[{{ $control->id }}]" value="{{ $result?->notes }}" placeholder="Assessment notes (optional)" aria-label="Notes for {{ $control->control_code }}">
                @else
                <div>{{ $result?->status ?? 'Not assessed' }}</div>
                <div>{{ $result?->notes ?? '—' }}</div>
                @endcan
            </div>
        @endforeach
        <div style="padding-top:16px">@can('assessments.write') <button class="button">Save results</button> @endcan</div>
    </section>
@can('assessments.write')
</form>
@endcan
@if($assessment->evidence->isNotEmpty())
<section class="card" style="margin-top:20px"><div class="section-head"><h2>Evidence files</h2><a href="{{ route('evidence.index') }}">Evidence library</a></div><table><thead><tr><th>Title</th><th>Control</th><th>Type</th><th>Uploaded</th></tr></thead><tbody>@foreach($assessment->evidence as $item)<tr><td>{{ $item->title }} · v{{ $item->version_number }} ({{ $item->purged_at ? "purged" : ($item->retired_at ? "retired" : $item->scan_status) }})</td><td>{{ $item->control?->control_code ?? 'General' }}</td><td>{{ $item->evidence_type }}</td><td>{{ $item->created_at->format('M j, Y') }}</td></tr>@endforeach</tbody></table></section>
@endif
@endsection

@extends('layouts.app')
@section('title', $assessment->title)
@section('content')
<div class="topbar"><div><div class="eyebrow">{{ $assessment->institution->name }} / {{ $assessment->assessment_date->format('M j, Y') }}</div><h1 class="title">{{ $assessment->title }}</h1></div><div class="toolbar"><a class="button secondary" href="{{ route('reports.summary', $assessment) }}">View report</a>@can('evidence.upload') <a class="button" href="{{ route('evidence.create', ['assessment_id' => $assessment->id]) }}">＋ Upload evidence</a> @endcan</div></div>
<p class="subtle">Framework: {{ $assessment->framework_version }} · {{ $score['legacy'] ? 'Legacy demo — historical unverified score, not comparable with v1' : 'PCI-Lite readiness checklist (not an official PCI DSS assessment)' }}</p>
@if(!$score['legacy'] && !$score['catalog_valid'])<p class="badge bad">Catalog incomplete — score unavailable</p>@endif
@if($assessment->status === 'Completed' && !$score['complete'])<p class="badge warn">Needs reassessment — completion criteria no longer met</p>@endif
<div class="grid stats">
    <div class="card"><div class="stat-label">{{ $score['legacy'] ? 'Historical demo score' : 'Readiness score' }}</div><div class="stat-value">{{ $score['score'] === null ? '—' : $score['score'].'%' }}</div></div>
    <div class="card"><div class="stat-label">Assessment coverage</div><div class="stat-value">{{ $score['coverage'] === null ? '—' : $score['coverage'].'%' }}</div></div>
    <div class="card"><div class="stat-label">Open gaps</div><div class="stat-value">{{ $score['gaps'] }}</div><div class="stat-note">{{ $score['non_compliant'] }} non-compliant · {{ $score['partial'] }} partial</div></div>
    <div class="card"><div class="stat-label">Not assessed</div><div class="stat-value">{{ $score['not_assessed'] }}</div><div class="stat-note">Unassessed v1 checkpoints earn zero points.</div></div>
</div>
@if(!$score['legacy'])
<section class="card"><h2>Requirement readiness</h2><table><thead><tr><th>PCI DSS requirement area</th><th>Readiness</th><th>Coverage</th><th>Gaps</th><th>Unassessed</th></tr></thead><tbody>
@foreach($score['requirements'] as $number => $summary)
<tr><td>{{ $number }} · {{ \App\Compliance\PciLiteFrameworkV1::GROUPS[$number][0] ?? 'Unknown' }}</td><td>{{ $summary['score'] === null || !$score['catalog_valid'] ? '—' : $summary['score'].'%' }}</td><td>{{ $summary['coverage'] }}%</td><td>{{ $summary['gaps'] }}</td><td>{{ $summary['not_assessed'] }}</td></tr>
@endforeach
</tbody></table></section>
@endif
@php($editable = $controls->contains(fn ($control) => !$tasks->has($control->id)))
@can('assessments.write')
<form method="post" action="{{ route('assessments.results', $assessment) }}">
    @csrf
    @if(!$score['legacy'])<input type="hidden" name="revision" value="{{ $assessment->result_revision }}">@endif
@endcan
<section class="card" style="margin-top:20px">
    <div class="section-head"><h2>Control assessment</h2>@can('assessments.write') @if($editable)<button class="button">Save results</button>@endif @endcan</div>
    <p class="subtle">V1: full credit for compliant checkpoints, half for partial, zero for non-compliant or unassessed. Only documented, evidence-supported N/A decisions leave the denominator. Compliant and N/A need independently reviewed clean evidence. Gaps need a remediation plan.</p>
    @foreach($controls->groupBy('requirement_number') as $number => $group)
        <h3>Requirement {{ $number }} · {{ $group->first()->category }}</h3>
        @foreach($group as $control)
            @php($result = $results->get($control->id))
            @php($row = $score['legacy'] ? null : $score['rows']->get($control->id))
            <div class="card" style="margin-bottom:10px">
                <strong>{{ $control->control_code }} · {{ $control->title }}</strong>
                <p class="subtle">{{ $control->description }}</p>
                @if($row)
                    @if($tasks->has($control->id))
                    <p><a href="{{ route('remediation.show', $tasks[$control->id]) }}">View remediation task #{{ $tasks[$control->id]->id }}</a> · Manage plans and close gaps through the register.</p>
                    @endif
                    <p>Effective: <strong>{{ $row['effective'] }}</strong> · {{ $row['evidence'] }} eligible evidence file(s) @if($row['reported'] !== $row['effective'])<span class="badge warn">Decision requires revalidation</span>@endif</p>
                    @if($control->recommendation)<p class="subtle">Suggested action: {{ $control->recommendation }}</p>@endif
                @endif
                @can('assessments.write')
                @if($tasks->has($control->id))
                <p>Reported: {{ $result?->status ?? 'Not assessed' }} · {{ $result?->notes ?? '—' }}</p>
                @if($result?->remediation_action)<p>Action: {{ $result->remediation_action }} · {{ $result->remediation_owner }} · {{ $result->remediation_due_on?->format('Y-m-d') }}</p>@endif
                <p class="subtle">Tracked checkpoint — manage changes and reopening through the linked remediation task.</p>
                @else
                <div class="field"><label for="status-{{ $control->id }}">Reported status</label><select id="status-{{ $control->id }}" name="statuses[{{ $control->id }}]">@foreach($statuses as $status)<option value="{{ $status }}" @selected(old('statuses.'.$control->id, $result?->status ?? 'Not assessed') === $status)>{{ $status }}</option>@endforeach</select></div>
                <div class="field"><label>Decision rationale</label><textarea name="notes[{{ $control->id }}]" maxlength="1000">{{ old('notes.'.$control->id, $result?->notes) }}</textarea></div>
                @if(!$score['legacy'])
                <div class="form-grid"><div class="field"><label>Remediation owner (for a gap)</label><input name="remediation_owner[{{ $control->id }}]" maxlength="120" value="{{ old('remediation_owner.'.$control->id, $result?->remediation_owner) }}"></div><div class="field"><label>Due date</label><input name="remediation_due_on[{{ $control->id }}]" type="date" value="{{ old('remediation_due_on.'.$control->id, $result?->remediation_due_on?->format('Y-m-d')) }}"></div></div>
                <div class="field"><label>Remediation action</label><textarea name="remediation_action[{{ $control->id }}]" maxlength="1000">{{ old('remediation_action.'.$control->id, $result?->remediation_action) }}</textarea></div>
                @endif
                @endif
                @else
                <p>Reported: {{ $result?->status ?? 'Not assessed' }} · {{ $result?->notes ?? '—' }}</p>
                @if($result?->remediation_action)<p>Action: {{ $result->remediation_action }} · {{ $result->remediation_owner }} · {{ $result->remediation_due_on?->format('Y-m-d') }}</p>@endif
                @endcan
                @if($result?->assessed_at)<div class="muted">Last assessed {{ $result->assessed_at->format('Y-m-d H:i') }}</div>@endif
            </div>
        @endforeach
    @endforeach
    @can('assessments.write') @if($editable)<button class="button">Save results</button>@endif @endcan
</section>
@can('assessments.write')
</form>
@endcan
@if($assessment->evidence->isNotEmpty())
<section class="card" style="margin-top:20px"><div class="section-head"><h2>Evidence files</h2><a href="{{ route('evidence.index') }}">Evidence library</a></div><table><thead><tr><th>Title</th><th>Control</th><th>Type</th><th>Uploaded</th></tr></thead><tbody>@foreach($assessment->evidence as $item)<tr><td>{{ $item->title }} · v{{ $item->version_number }} ({{ $item->purged_at ? "purged" : ($item->retired_at ? "retired" : $item->scan_status) }})</td><td>{{ $item->control?->control_code ?? 'General' }}</td><td>{{ $item->evidence_type }}</td><td>{{ $item->created_at->format('M j, Y') }}</td></tr>@endforeach</tbody></table></section>
@endif
@endsection

@extends('layouts.app')
@section('title', 'Assessment report')
@section('content')
<div class="topbar"><div><div class="eyebrow">ASSESSMENT REPORT · {{ $assessment->institution->name }}</div><h1 class="title">{{ $assessment->title }}</h1><p class="subtle">{{ $assessment->assessment_date->format('M j, Y') }} · {{ $assessment->status === 'Completed' && !$score['complete'] ? 'Needs reassessment' : $assessment->status }} · {{ $assessment->framework_version }}</p></div><div class="toolbar"><a class="button secondary" href="{{ route('assessments.show', $assessment) }}">Assessment</a>@can('reports.export') <a class="button" href="{{ route('reports.csv', $assessment) }}">Export CSV</a> @endcan</div></div>
<p class="subtle">{{ $score['legacy'] ? 'Legacy demo — historical unverified score, not comparable with v1.' : 'Internal readiness checklist, not a PCI DSS assessment or certification. Completion means assessment work is documented, not that all controls meet requirements.' }}</p>
<div class="grid stats">
    <div class="card"><div class="stat-label">{{ $score['legacy'] ? 'Historical demo score' : 'Readiness score' }}</div><div class="stat-value">{{ $score['score'] === null ? '—' : $score['score'].'%' }}</div></div>
    <div class="card"><div class="stat-label">Coverage</div><div class="stat-value">{{ $score['coverage'] === null ? '—' : $score['coverage'].'%' }}</div></div>
    <div class="card"><div class="stat-label">Open gaps</div><div class="stat-value">{{ $score['gaps'] }}</div></div>
    <div class="card"><div class="stat-label">Not assessed</div><div class="stat-value">{{ $score['not_assessed'] }}</div></div>
</div>
@if(!$score['legacy'])
<section class="card"><h2>Requirement summary</h2><table><thead><tr><th>Requirement</th><th>Readiness</th><th>Coverage</th><th>Gaps</th><th>Not assessed</th></tr></thead><tbody>
@foreach($score['requirements'] as $n => $summary)<tr><td>{{ $n }} · {{ \App\Compliance\PciLiteFrameworkV1::GROUPS[$n][0] ?? 'Unknown' }}</td><td>{{ $summary['score'] === null || !$score['catalog_valid'] ? '—' : $summary['score'].'%' }}</td><td>{{ $summary['coverage'] }}%</td><td>{{ $summary['gaps'] }}</td><td>{{ $summary['not_assessed'] }}</td></tr>@endforeach
</tbody></table></section>
<section class="card" style="margin-top:16px"><h2>Gap and reassessment queue</h2><p class="subtle">Overdue first, then recorded non-compliance, unassessed checkpoints and partial implementation. This is a workflow order, not an official risk ranking.</p>
<table><thead><tr><th>Checkpoint</th><th>Effective status</th><th>Remediation</th><th>Owner / due date</th></tr></thead><tbody>
@forelse($score['queue'] as $row)
<tr><td>{{ $row['control']->control_code }} · {{ $row['control']->title }} @if($row['task'])<div><a href="{{ route('remediation.show', $row['task']) }}">Remediation #{{ $row['task']->id }}</a></div>@endif</td><td>{{ $row['effective'] }} @if($row['reported'] !== $row['effective']) (reported {{ $row['reported'] }}) @endif</td><td>{{ $row['result']?->remediation_action ?: $row['control']->recommendation }}</td><td>{{ $row['result']?->remediation_owner ?: 'Unassigned' }} · {{ $row['result']?->remediation_due_on?->format('Y-m-d') ?? 'No due date' }} @if($row['result']?->remediation_due_on?->lt(today())) <span class="badge bad">Overdue</span>@endif</td></tr>
@empty<tr><td colspan="4">No recorded gaps or unassessed checkpoints.</td></tr>@endforelse
</tbody></table></section>
@else
<section class="card"><h2>Legacy gaps</h2><table><thead><tr><th>Control</th><th>Status</th><th>Notes</th></tr></thead><tbody>
@forelse($assessment->results->whereIn('status', ['Partially compliant','Non-compliant']) as $result)<tr><td>{{ $result->control->control_code }} · {{ $result->control->title }}</td><td>{{ $result->status }}</td><td>{{ $result->notes ?: 'Follow-up required' }}</td></tr>@empty<tr><td colspan="3">No legacy gaps recorded.</td></tr>@endforelse
</tbody></table></section>
@endif
@endsection

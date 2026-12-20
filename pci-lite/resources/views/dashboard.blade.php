@extends('layouts.app')
@section('title', 'Overview')
@section('content')
<div class="topbar"><div><div class="eyebrow">COMPLIANCE WORKSPACE</div><h1 class="title">Overview</h1></div>@can('assessments.write') <a class="button" href="{{ route('assessments.create') }}">＋ New assessment</a> @endcan</div>
<div class="grid stats">
    <div class="card"><div class="stat-label">Institutions</div><div class="stat-value">{{ $institutions }}</div><div class="stat-note">Organisations in workspace</div></div>
    <div class="card"><div class="stat-label">PCI controls</div><div class="stat-value">{{ $controls }}</div><div class="stat-note">Across 12 requirements</div></div>
    <div class="card"><div class="stat-label">Assessments</div><div class="stat-value">{{ $assessments->count() }}</div><div class="stat-note">Saved review records</div></div>
    <div class="card"><div class="stat-label">Average score</div><div class="stat-value">{{ $average }}%</div><div class="stat-note">{{ $gaps }} open control gaps</div></div>
</div>
<section class="card">
    <div class="section-head"><h2>Recent assessments</h2><a href="{{ route('assessments.index') }}">View all →</a></div>
    <table><thead><tr><th>Assessment</th><th>Institution</th><th>Date</th><th>Score</th><th>Status</th><th></th></tr></thead><tbody>
    @forelse($assessments as $assessment)
        @php($score = $scores[$assessment->id])
        <tr><td><a href="{{ route('assessments.show', $assessment) }}"><strong>{{ $assessment->title }}</strong></a></td><td>{{ $assessment->institution->name }}</td><td>{{ $assessment->assessment_date->format('M j, Y') }}</td><td><div class="score-layout"><span>{{ $score['score'] }}%</span><div class="progress" style="width:82px"><span style="width:{{ $score['score'] }}%"></span></div></div></td><td><span class="badge {{ $assessment->status === 'Completed' ? 'good' : 'warn' }}">{{ $assessment->status }}</span></td><td><a href="{{ route('reports.summary', $assessment) }}">Report</a></td></tr>
    @empty<tr><td colspan="6" class="muted">No assessments yet. Create an institution and start an assessment.</td></tr>@endforelse
    </tbody></table>
</section>
<p class="subtle" style="margin-top:18px">PCI-Lite is a compliance management aid and does not certify PCI DSS compliance.</p>
@endsection

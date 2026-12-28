@extends('layouts.app')
@section('title', 'Overview')
@section('content')
<div class="topbar"><div><div class="eyebrow">COMPLIANCE WORKSPACE</div><h1 class="title">Overview</h1></div>@can('assessments.write') <a class="button" href="{{ route('assessments.create') }}">＋ New assessment</a> @endcan</div>
<div class="grid stats">
    <div class="card"><div class="stat-label">Institutions</div><div class="stat-value">{{ $institutions }}</div><div class="stat-note">Organisations assigned to you</div></div>
    <div class="card"><div class="stat-label">V1 checkpoints</div><div class="stat-value">{{ $controls }}</div><div class="stat-note">Across 12 requirements</div></div>
    <div class="card"><div class="stat-label">Assessments</div><div class="stat-value">{{ $assessments->count() }}</div><div class="stat-note">Saved review records</div></div>
    <div class="card"><div class="stat-label">Average v1 readiness</div><div class="stat-value">{{ $average === null ? '—' : $average.'%' }}</div><div class="stat-note">{{ $gaps }} v1 gaps · {{ $unassessed }} unassessed</div></div>
</div>
<section class="card flow-card">
    <div class="section-head"><h2>Quick actions</h2></div>
    <div class="toolbar">
        <a class="button secondary" href="{{ route('reports.monitoring') }}">Review alerts</a>
        <a class="button secondary" href="{{ route('reports.analytics') }}">View reports</a>
        @can('assessments.write')<a class="button secondary" href="{{ route('assessments.create') }}">Start assessment</a>@endcan
        @can('access.request')<a class="button secondary" href="{{ route('admin.access.index') }}">Manage access requests</a>@endcan
    </div>
</section>
<section class="card">
    <div class="section-head"><h2>Recent assessments</h2><a href="{{ route('assessments.index') }}">View all →</a></div>
    <table><thead><tr><th>Assessment</th><th>Institution</th><th>Date</th><th>Score</th><th>Status</th><th></th></tr></thead><tbody>
    @forelse($assessments as $assessment)
        @php($score = $scores[$assessment->id])
        <tr><td><a href="{{ route('assessments.show', $assessment) }}"><strong>{{ $assessment->title }}</strong></a></td><td>{{ $assessment->institution->name }}</td><td>{{ $assessment->assessment_date->format('M j, Y') }}</td><td><div class="score-layout"><span>{{ $score['score'] === null ? '—' : $score['score'].'%' }}{{ $score['legacy'] ? ' (legacy)' : '' }}</span><div class="progress" style="width:82px"><span style="width:{{ $score['score'] ?? 0 }}%"></span></div></div></td><td><span class="badge {{ $assessment->status === 'Completed' && $score['complete'] ? 'good' : 'warn' }}">{{ $assessment->status === 'Completed' && !$score['complete'] ? 'Needs reassessment' : $assessment->status }}</span></td><td><a href="{{ route('reports.summary', $assessment) }}">Report</a></td></tr>
    @empty<tr><td colspan="6" class="muted">No assessments in your assigned institutions.</td></tr>@endforelse
    </tbody></table>
</section>
<p class="subtle" style="margin-top:18px">{{ $legacyCount }} legacy demo assessment(s) are excluded from the v1 average. PCI-Lite is a compliance management aid and does not certify PCI DSS compliance.</p>
@endsection

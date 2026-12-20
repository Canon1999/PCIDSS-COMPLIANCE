@extends('layouts.app')
@section('title', 'Risk and remediation')
@section('content')
<div class="topbar"><div><h1 class="title">Risk &amp; remediation</h1><p class="subtle">Recorded v1 assessment gaps across your assigned institutions.</p></div></div>
<div class="grid stats">
<div class="card"><div class="stat-label">Active tasks</div><div class="stat-value">{{ $openCount }}</div></div>
<div class="card"><div class="stat-label">High / critical</div><div class="stat-value">{{ $highCount }}</div></div>
<div class="card"><div class="stat-label">Overdue</div><div class="stat-value">{{ $overdueCount }}</div></div>
<div class="card"><div class="stat-label">Unclassified</div><div class="stat-value">{{ $unclassifiedCount }}</div></div>
</div>
<form class="card" method="get" action="{{ route('remediation.index') }}">
<div class="form-grid">
<div class="field"><label for="severity">Risk severity</label><select id="severity" name="severity"><option value="">All severities</option>@foreach(['Unclassified','Low','Medium','High','Critical'] as $s)<option @selected(($filters['severity'] ?? '') === $s)>{{ $s }}</option>@endforeach</select></div>
<div class="field"><label for="state">Status</label><select id="state" name="state"><option value="">All statuses</option>@foreach(['Open','In progress','Pending verification','Closed','Needs reassessment'] as $s)<option @selected(($filters['state'] ?? '') === $s)>{{ $s }}</option>@endforeach</select></div>
</div>
<label><input type="checkbox" name="overdue" value="1" @checked(!empty($filters['overdue']))> Overdue only</label>
<label><input type="checkbox" name="mine" value="1" @checked(!empty($filters['mine']))> Assigned to me</label>
<button class="button">Filter</button> <a class="button secondary" href="{{ route('remediation.index') }}">Clear</a>
</form>
<section class="card" style="margin-top:16px"><table><thead><tr><th>Checkpoint</th><th>Institution / assessment</th><th>Severity</th><th>Owner</th><th>Due</th><th>Status</th></tr></thead><tbody>
@forelse($tasks as $row)
@php($task = $row['task'])
<tr><td><a href="{{ route('remediation.show', $task) }}"><strong>{{ $task->control->control_code }}</strong> · {{ $task->control->title }}</a></td><td>{{ $task->assessment->institution->name }}<div class="muted">{{ $task->assessment->title }}</div></td><td><span class="badge {{ in_array($task->severity(), ['High','Critical']) ? 'bad' : 'warn' }}">{{ $task->severity() }} {{ $task->riskScore() ?? '—' }}</span></td><td>{{ $task->assignee_id ? $task->owner_label : 'Unassigned' }}</td><td>{{ $task->due_on?->format('Y-m-d') ?? '—' }} @if($row['overdue'])<span class="badge bad">Overdue</span>@endif</td><td>{{ $row['state'] }}</td></tr>
@empty<tr><td colspan="6">No tasks match these filters.</td></tr>@endforelse
</tbody></table>{{ $tasks->links() }}</section>
<p class="subtle">Risk is an internal 1–25 prioritization score, not an official PCI DSS rating. Unclassified tasks need attention.</p>
@endsection

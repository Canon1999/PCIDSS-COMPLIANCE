@extends('layouts.app')
@section('title', 'Remediation task')
@section('content')
<div class="topbar"><div><div class="eyebrow"><a href="{{ route('remediation.index') }}">Risk &amp; remediation</a> / #{{ $task->id }}</div><h1 class="title">{{ $task->control->title }}</h1><p>{{ $task->assessment->institution->name }} · <a href="{{ route('assessments.show', $task->assessment) }}">{{ $task->assessment->title }}</a></p></div></div>
<section class="card">
<h2>{{ $state }} · cycle {{ $task->cycle }}</h2>
<p><strong>Risk:</strong> {{ $task->severity() }} ({{ $task->riskScore() ?? 'Unrated' }}) · likelihood {{ $task->likelihood ?? '—' }} × impact {{ $task->impact ?? '—' }}</p>
<p>{{ $task->risk_rationale ?? 'Risk rationale not yet recorded.' }}</p>
<p><strong>Action:</strong> {{ $task->action ?? 'Not documented' }}</p>
<p><strong>Assigned:</strong> {{ $task->assignee_id ? $task->owner_label : 'Unassigned' }} · <strong>Due:</strong> {{ $task->due_on?->format('Y-m-d') ?? '—' }}</p>
@if($task->evidence_id)<p>Closure evidence #{{ $task->evidence_id }} @if($task->evidence && auth()->user()->can('evidence.download') && $task->evidence->available()) · <a href="{{ route('evidence.download', $task->evidence) }}">Download</a>@endif</p>@endif
@if($task->verification_note)<p><strong>Verification note:</strong> {{ $task->verification_note }}</p>@endif
@if($state === 'Needs reassessment')<p class="badge warn">Closure evidence is no longer eligible. Reopen and verify again.</p>@endif
</section>
@can('remediation.manage')
@if(in_array($task->status, ['Open','In progress']))
<form class="card form-card" style="margin-top:16px" method="post" action="{{ route('remediation.plan', $task) }}">
@csrf <input type="hidden" name="revision" value="{{ $task->revision }}">
<h2>Assign and assess risk</h2>
<div class="field"><label for="assignee_id">Assigned user</label><select id="assignee_id" name="assignee_id" required><option value="">Select eligible institution member</option>@foreach($members as $member)<option value="{{ $member->id }}" @selected(old('assignee_id', $task->assignee_id) == $member->id)>{{ $member->name }}</option>@endforeach</select></div>
<div class="form-grid"><div class="field"><label for="likelihood">Likelihood (1 rare – 5 almost certain)</label><input id="likelihood" type="number" min="1" max="5" name="likelihood" value="{{ old('likelihood', $task->likelihood) }}" required></div><div class="field"><label for="impact">Impact (1 negligible – 5 severe)</label><input id="impact" type="number" min="1" max="5" name="impact" value="{{ old('impact', $task->impact) }}" required></div></div>
<div class="field"><label for="risk_rationale">Risk rationale</label><textarea id="risk_rationale" name="risk_rationale" maxlength="1000" required>{{ old('risk_rationale', $task->risk_rationale) }}</textarea></div>
<div class="field"><label for="action">Corrective action</label><textarea id="action" name="action" maxlength="1000" required>{{ old('action', $task->action) }}</textarea></div>
<div class="field"><label for="due_on">Due date</label><input id="due_on" name="due_on" type="date" value="{{ old('due_on', $task->due_on?->format('Y-m-d')) }}" required></div>
<button class="button">Save plan</button></form>
@elseif($task->status === 'Closed')
<form class="card" style="margin-top:16px" method="post" action="{{ route('remediation.reopen', $task) }}">@csrf <input type="hidden" name="revision" value="{{ $task->revision }}"><h2>Reopen task</h2><div class="field"><label>Reason</label><textarea name="note" maxlength="1000" required></textarea></div><button class="button">Reopen for reassessment</button></form>
@endif
@endcan
@can('remediation.work')
@if((int) auth()->id() === (int) $task->assignee_id)
@if($task->status === 'Open')
<form class="card" style="margin-top:16px" method="post" action="{{ route('remediation.start', $task) }}">@csrf <input type="hidden" name="revision" value="{{ $task->revision }}"><button class="button">Start work</button></form>
@elseif($task->status === 'In progress')
<form class="card" style="margin-top:16px" method="post" action="{{ route('remediation.submit', $task) }}">@csrf <input type="hidden" name="revision" value="{{ $task->revision }}"><h2>Submit for independent verification</h2>
<div class="field"><label for="evidence_id">Fresh clean independently reviewed evidence</label><select id="evidence_id" name="evidence_id" required><option value="">Select evidence</option>@foreach($eligible as $item)<option value="{{ $item->id }}">#{{ $item->id }} · {{ $item->title }} v{{ $item->version_number }}</option>@endforeach</select></div>
<div class="field"><label>Work and retest summary</label><textarea name="note" maxlength="1000" required></textarea></div><button class="button">Submit</button></form>
@endif
@endif
@endcan
@can('remediation.verify')
@if($task->status === 'Pending verification' && !in_array((int)auth()->id(), [(int)$task->created_by,(int)$task->assignee_id,(int)$task->submitted_by], true))
<form class="card" style="margin-top:16px" method="post" action="{{ route('remediation.verify', $task) }}">@csrf <input type="hidden" name="revision" value="{{ $task->revision }}"><h2>Independent verification</h2><p class="subtle">Inspect the selected evidence and retest. Approval resolves the checkpoint; rejection returns it to the worker.</p><div class="field"><label>Verification rationale</label><textarea name="note" maxlength="1000" required></textarea></div>
<button class="button" name="decision" value="approve">Verify and close</button> <button class="button secondary" name="decision" value="reject">Return for changes</button></form>
@endif
@endcan
<section class="card" style="margin-top:16px"><h2>History</h2><table><thead><tr><th>When</th><th>Cycle / event</th><th>Status</th><th>Actor</th><th>Risk / due</th><th>Note / plan</th></tr></thead><tbody>@foreach($task->events as $event)<tr><td>{{ $event->occurred_at->format('Y-m-d H:i') }}</td><td>{{ $event->cycle }} · {{ $event->event }}</td><td>{{ $event->from_status ?? '—' }} → {{ $event->to_status }}</td><td>{{ $event->actor_id ? 'User #'.$event->actor_id : 'Migration' }}</td><td>{{ $event->likelihood && $event->impact ? $event->likelihood*$event->impact : '—' }} · {{ $event->due_on?->format('Y-m-d') ?? '—' }}</td><td>{{ $event->note ?? '—' }} @if($event->event === 'plan_updated')<div>{{ $event->owner_label }}: {{ $event->action }}</div><div>{{ $event->risk_rationale }}</div>@endif</td></tr>@endforeach</tbody></table></section>
@endsection

@extends('layouts.app')
@section('title', 'Assessments')
@section('content')
<div class="topbar"><div><div class="eyebrow">COMPLIANCE REVIEWS</div><h1 class="title">Assessments</h1></div>@can('assessments.write') <a class="button" href="{{ route('assessments.create') }}">＋ New assessment</a> @endcan</div>
<section class="card"><table><thead><tr><th>Assessment</th><th>Institution</th><th>Assessment date</th><th>Controls recorded</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($assessments as $assessment)
<tr><td><a href="{{ route('assessments.show', $assessment) }}"><strong>{{ $assessment->title }}</strong></a></td><td>{{ $assessment->institution->name }}</td><td>{{ $assessment->assessment_date->format('M j, Y') }}</td><td>{{ $assessment->results->whereNotIn('status', ['Not assessed'])->count() }}</td><td><span class="badge {{ $assessment->status === 'Completed' ? 'good' : 'warn' }}">{{ $assessment->status }}</span></td><td><a href="{{ route('reports.summary', $assessment) }}">Report</a></td></tr>
@empty<tr><td colspan="6" class="muted">No assessments yet.</td></tr>@endforelse
</tbody></table>{{ $assessments->links() }}</section>
@endsection

@extends('layouts.app')
@section('title', 'Assessment report')
@section('content')
<div class="topbar"><div><div class="eyebrow">ASSESSMENT REPORT · {{ $assessment->institution->name }}</div><h1 class="title">{{ $assessment->title }}</h1><p class="subtle">{{ $assessment->assessment_date->format('M j, Y') }} · {{ $assessment->status }}</p></div><div class="toolbar"><a class="button secondary" href="{{ route('assessments.show', $assessment) }}">Assessment</a>@can('reports.export') <a class="button" href="{{ route('reports.csv', $assessment) }}">Export CSV</a> @endcan</div></div>
<div class="grid stats">
    <div class="card"><div class="stat-label">Compliance score</div><div class="stat-value">{{ $score['score'] }}%</div></div>
    <div class="card"><div class="stat-label">Compliant</div><div class="stat-value">{{ $score['compliant'] }}</div></div>
    <div class="card"><div class="stat-label">Partial compliance</div><div class="stat-value">{{ $score['partial'] }}</div></div>
    <div class="card"><div class="stat-label">Non-compliant</div><div class="stat-value">{{ $score['non_compliant'] }}</div></div>
</div>
<section class="card"><h2 style="margin-top:0">Control gaps</h2>
    <table><thead><tr><th>Control</th><th>Requirement</th><th>Status</th><th>Notes</th></tr></thead><tbody>
    @php($gaps = $assessment->results->whereIn('status', ['Partially compliant', 'Non-compliant']))
    @forelse($gaps as $result)<tr><td><strong>{{ $result->control->control_code }} · {{ $result->control->title }}</strong></td><td>{{ $result->control->category }}</td><td><span class="badge {{ $result->status === 'Non-compliant' ? 'bad' : 'warn' }}">{{ $result->status }}</span></td><td>{{ $result->notes ?: 'Follow-up required' }}</td></tr>
    @empty<tr><td colspan="4" class="muted">No open gaps recorded.</td></tr>@endforelse
    </tbody></table>
    <p class="subtle" style="margin-top:20px">This report is an internal assessment aid. It is not a PCI DSS Attestation of Compliance or certification.</p>
</section>
@endsection

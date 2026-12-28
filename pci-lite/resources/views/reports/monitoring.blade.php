@extends('layouts.app')
@section('title', 'Compliance monitoring')
@section('content')
<div class="topbar"><div><h1 class="title">Compliance monitoring</h1><p class="subtle">Scheduled internal readiness alerts and follow-up deadlines.</p></div></div>
<section class="card" style="margin-bottom:18px">
    <h2 style="font-size:16px;margin-top:0">Choose an institution</h2>
    <div class="toolbar" style="flex-wrap:wrap">
        @forelse($institutions as $choice)
            <a class="button {{ $institution && $institution->id === $choice->id ? '' : 'secondary' }}" href="{{ route('reports.monitoring', $choice) }}">{{ $choice->name }}</a>
        @empty
            <p class="muted">No institutions are assigned to your account.</p>
        @endforelse
    </div>
</section>
@if($institution)
    <section class="card" style="margin-bottom:18px">
        <div class="section-head"><h2>{{ $institution->name }}</h2><a href="{{ route('reports.analytics', $institution) }}">Readiness analytics</a></div>
        @if($stale)
            <p class="errors">Monitoring failed, is stale or has never completed. Alerts may be incomplete. Contact your server operator.</p>
        @endif
        @if($lastFailure)<p class="subtle">Most recent failed scan: {{ $lastFailure }} UTC.</p>@endif
        <p class="subtle">Last successful scan: {{ $lastSuccess ? $lastSuccess.' UTC' : 'Never' }}. Alerts are updated by the scheduled job, not live evidence scanning.</p>
        <div class="grid stats">
            @foreach(['critical' => 'Critical', 'high' => 'High', 'warning' => 'Warning'] as $key => $label)
                <div><div class="stat-label">{{ $label }} alerts</div><div class="stat-value">{{ $counts[$key] ?? 0 }}</div></div>
            @endforeach
            <div><div class="stat-label">Total active</div><div class="stat-value">{{ array_sum($counts) }}</div></div>
        </div>
        <p class="subtle">Alert severity is an internal prioritization rule. Multiple conditions can apply to the same record; alerts are not unique risk counts.</p>
    </section>
    <section class="card">
        <h2>Active alerts</h2>
        <table><thead><tr><th>Condition</th><th>Priority</th><th>Source</th><th>Due date</th><th>First detected (UTC)</th></tr></thead><tbody>
        @forelse($alerts as $alert)
            <tr><td>{{ $labels[$alert->kind] ?? 'Unknown condition' }}</td>
                <td><span class="badge {{ $alert->severity === 'warning' ? 'warn' : 'bad' }}">{{ ucfirst($alert->severity) }}</span></td>
                <td>{{ str_replace('_', ' ', ucfirst($alert->source_type)) }} #{{ $alert->source_id }}</td>
                <td>{{ $alert->due_on ?? '—' }}</td><td>{{ $alert->first_seen_at }}</td></tr>
        @empty
            <tr><td colspan="5">{{ $stale ? 'No current scan results.' : 'No active alerts detected by the last scan.' }}</td></tr>
        @endforelse
        </tbody></table>
        {{ $alerts->links() }}
        <p class="subtle">Alert resolution follows the underlying evidence, assessment or remediation workflow at the next successful scan. No manual dismissal or automatic compliance approval.</p>
    </section>
@else
    <p class="muted">Select an institution to see its monitoring status and active alerts.</p>
@endif
@endsection

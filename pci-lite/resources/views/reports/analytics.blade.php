@extends('layouts.app')
@section('title', 'Reporting & analytics')
@section('content')
<div class="topbar"><div><h1 class="title">Reporting &amp; analytics</h1><p class="subtle">Readiness, risk and evidence across your assigned institutions.</p></div></div>
<div class="card" style="margin-bottom:18px">
    <h2 style="margin-top:0;font-size:16px">Choose an institution</h2>
    <div class="toolbar" style="flex-wrap:wrap">
        @forelse($institutions as $choice)
            <a class="button {{ ($report && $report['institution']->id === $choice->id) ? '' : 'secondary' }}" href="{{ route('reports.analytics', $choice) }}" @if($report && $report['institution']->id === $choice->id) aria-current="page" @endif>{{ $choice->name }}</a>
        @empty
            <p class="muted">No institutions are assigned to your account.</p>
        @endforelse
    </div>
</div>
@if($report)
    @can('reports.export')
    <div class="toolbar" style="margin-bottom:16px;flex-wrap:wrap">
        <a class="button" href="{{ route('reports.analytics.csv', $report['institution']) }}">Export readiness CSV</a>
        <a class="button secondary" href="{{ route('reports.analytics.print', $report['institution']) }}">Print / save executive PDF</a>
        <a href="{{ route('mfa.stepup') }}">Refresh security verification</a>
    </div>
    @endcan
    @include('reports.analytics-content')
@else
    <p class="muted">Select an institution to view its assessment history and latest readiness metrics.</p>
@endif
@endsection

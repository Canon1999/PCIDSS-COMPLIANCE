@php
    $latest = $report['latest'];
    $score = $report['latestScore'];
    $risk = $report['risk'];
    $evidence = $report['evidence'];
@endphp
<section class="card" style="margin-bottom:18px">
    <div class="section-head"><h2>{{ $report['institution']->name }}</h2><span class="subtle">{{ $report['generatedAt'] }}</span></div>
    <p class="subtle">PCI-Lite internal readiness only — not PCI DSS certification. Scores use the versioned 36-checkpoint framework. Figures below refer to the latest v1 assessment by assessment date (then ID).</p>
    @if(!$latest)
        <p>No v1 assessments are available for this institution.</p>
    @else
        <p><strong>{{ $latest->title }}</strong> · {{ $latest->assessment_date->toDateString() }} · {{ $latest->framework_version }}</p>
        @if(!$score['catalog_valid'])
            <p class="errors">Catalog validation failed. Readiness and coverage are unavailable; investigate the catalog before interpreting scores.</p>
        @endif
        <div class="grid stats">
            @foreach(['Readiness' => $score['catalog_valid'] && $score['score'] !== null ? $score['score'].'%' : '—',
                      'Coverage' => $score['catalog_valid'] ? $score['coverage'].'%' : '—',
                      'Control gaps' => $score['catalog_valid'] ? $score['gaps'] : '—',
                      'Not assessed' => $score['catalog_valid'] ? $score['not_assessed'] : '—'] as $label => $value)
                <div><div class="stat-label">{{ $label }}</div><div class="stat-value">{{ $value }}</div></div>
            @endforeach
        </div>
        @unless(request()->routeIs('reports.analytics.print'))
            <a href="{{ route('reports.summary', $latest) }}">Open technical assessment report</a>
        @endunless
    @endif
</section>
@if($latest)
    @if($score['catalog_valid'])
    <section class="card" style="margin-bottom:18px">
        <h2>Readiness by requirement</h2>
        <table><thead><tr><th>Requirement family</th><th>Readiness</th><th>Coverage</th><th>Gaps</th><th>Not assessed</th></tr></thead>
        <tbody>
        @foreach($score['requirements'] as $n => $summary)
            <tr><td>{{ $n }} · {{ \App\Compliance\PciLiteFrameworkV1::GROUPS[$n][0] ?? 'Unknown' }}</td>
            <td>{{ $summary['score'] === null ? '—' : $summary['score'].'%' }}<div class="progress" aria-hidden="true"><span style="width:{{ $summary['score'] ?? 0 }}%"></span></div></td>
            <td>{{ $summary['coverage'] }}%</td><td>{{ $summary['gaps'] }}</td><td>{{ $summary['not_assessed'] }}</td></tr>
        @endforeach
        </tbody></table>
    </section>
    <section class="card" style="margin-bottom:18px">
        <h2>Effective control decisions</h2>
        <table><thead><tr><th>Status</th><th>Checkpoints</th></tr></thead><tbody>
        @foreach(['Compliant' => 'compliant', 'Partially compliant' => 'partial', 'Non-compliant' => 'non_compliant', 'Not applicable' => 'not_applicable', 'Not assessed' => 'not_assessed'] as $label => $key)
            <tr><td>{{ $label }}</td><td>{{ $score[$key] }}</td></tr>
        @endforeach
        </tbody></table>
    </section>
    @endif
    <section class="card" style="margin-bottom:18px">
        <h2>Remediation and risk</h2>
        <p class="subtle">Effective status is used: invalidated closure evidence counts as needs reassessment. Severity is the internal 5×5 risk scale, not an official PCI DSS risk designation.</p>
        <div class="grid stats">
            @foreach(['Open tasks' => 'open', 'Overdue' => 'overdue', 'Critical' => 'critical', 'High' => 'high', 'Unclassified' => 'unclassified', 'Awaiting verification' => 'awaiting_verification', 'Needs reassessment' => 'needs_reassessment', 'Verified closed' => 'closed'] as $label => $key)
                <div><div class="stat-label">{{ $label }}</div><div class="stat-value">{{ $risk[$key] }}</div></div>
            @endforeach
        </div>
    </section>
    <section class="card" style="margin-bottom:18px">
        <h2>Evidence review status</h2>
        <p class="subtle">All evidence records for the latest assessment, including unlinked records. Eligibility reflects current metadata; this report does not decrypt or independently retest files.</p>
        <table><thead><tr><th>Category</th><th>Records</th></tr></thead><tbody>
        @foreach(['Eligible (clean, independently reviewed)' => 'eligible', 'Clean — awaiting review' => 'awaiting_review', 'Unavailable or not eligible' => 'unavailable', 'Retired or purged' => 'retired', 'Total records' => 'total'] as $label => $key)
            <tr><td>{{ $label }}</td><td>{{ $evidence[$key] }}</td></tr>
        @endforeach
        </tbody></table>
    </section>
@endif
<section class="card">
    <h2>Assessment comparison</h2>
    <p class="subtle">Current recalculation of prior assessments, not a historical snapshot. Evidence changes can alter earlier scores. Latest {{ \App\Services\ReportingAnalytics::HISTORY_LIMIT }} v1 assessments at most, oldest to newest. {{ $report['excludedCount'] }} non-v1 assessment(s) excluded. @if($report['truncated']) Older v1 assessments are outside this comparison window. @endif</p>
    <table><thead><tr><th>Date</th><th>Assessment</th><th>Readiness</th><th>Coverage</th><th>Gaps</th></tr></thead>
    <tbody>
    @forelse($report['history'] as $row)
        <tr><td>{{ $row['date'] }}</td><td>
        @if(request()->routeIs('reports.analytics.print'))
            {{ $row['title'] }}
        @else
            <a href="{{ route('reports.summary', $row['id']) }}">{{ $row['title'] }}</a>
        @endif
        @unless($row['valid']) <span class="badge bad">Invalid catalog</span> @endunless
        </td><td>{{ $row['readiness'] === null ? '—' : $row['readiness'].'%' }}<div class="progress" aria-hidden="true"><span style="width:{{ $row['readiness'] ?? 0 }}%"></span></div></td>
        <td>{{ $row['coverage'] === null ? '—' : $row['coverage'].'%' }}</td><td>{{ $row['gaps'] ?? '—' }}</td></tr>
    @empty<tr><td colspan="5">No comparable v1 assessments.</td></tr>@endforelse
    </tbody></table>
</section>

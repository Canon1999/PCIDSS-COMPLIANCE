<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use App\Services\ComplianceMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MonitoringController extends Controller
{
    public function index(Request $request, ?Institution $institution = null)
    {
        $institutions = Institution::visibleTo($request->user())->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $alerts = null;
        $counts = [];
        $lastSuccess = null;
        $lastFailure = null;
        $stale = true;
        if ($institution) {
            // Same explicit membership check as reporting. No client-supplied alert IDs.
            $institution = Institution::visibleTo($request->user())->whereKey($institution->id)->firstOrFail();
            $active = DB::table('monitoring_alerts')->where('institution_id', $institution->id)->whereNull('resolved_at');
            $counts = (clone $active)->selectRaw('severity, count(*) as total')->groupBy('severity')->pluck('total', 'severity')->all();
            $alerts = $active->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 ELSE 2 END")
                ->orderBy('due_on')->orderBy('id')->paginate(20);
            $status = DB::table('monitoring_status')->where('institution_id', $institution->id)->first();
            $lastSuccess = $status?->last_success_at;
            $lastFailure = $status?->last_failure_at;
            $hours = max(1, min(168, (int) config('monitoring.stale_hours', 36)));
            $stale = $lastFailure !== null || !$lastSuccess || CarbonImmutable::parse($lastSuccess, 'UTC')->lt(CarbonImmutable::now('UTC')->subHours($hours));
        }
        return view('reports.monitoring', compact('institutions', 'institution', 'alerts', 'counts', 'lastSuccess', 'lastFailure', 'stale')
            + ['labels' => ComplianceMonitor::LABELS]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Institution;
use App\Services\ReportingAnalytics;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public function index(Request $request, ReportingAnalytics $analytics, ?Institution $institution = null)
    {
        $institutions = Institution::visibleTo($request->user())->orderBy('name')->orderBy('id')->get(['id', 'name']);
        return view('reports.analytics', [
            'institutions' => $institutions,
            'report' => $institution ? $analytics->forInstitution($request->user(), $institution) : null,
        ]);
    }

    public function print(Request $request, Institution $institution, ReportingAnalytics $analytics)
    {
        return view('reports.print', ['report' => $analytics->forInstitution($request->user(), $institution)]);
    }

    private function safeCell(mixed $value): string
    {
        $text = (string) $value;
        return preg_match('/^\s*[=+@-]|^[\x00-\x1f]/u', $text) ? "'".$text : $text;
    }

    public function csv(Request $request, Institution $institution, ReportingAnalytics $analytics): StreamedResponse
    {
        $report = $analytics->forInstitution($request->user(), $institution);
        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Institution', 'Assessment ID', 'Assessment date', 'Assessment', 'Framework', 'Catalog valid',
                'Readiness percent', 'Coverage percent', 'Open gaps', 'Not assessed', 'Calculated at UTC',
                'Comparison basis'], ',', '"', '');
            foreach ($report['history'] as $row) {
                fputcsv($out, array_map($this->safeCell(...), [
                    $report['institution']->name, $row['id'], $row['date'], $row['title'], $row['framework'],
                    $row['valid'] ? 'Yes' : 'No', $row['readiness'], $row['coverage'], $row['gaps'],
                    $row['unassessed'], $report['generatedAt'], 'Current recalculation; not a historical snapshot',
                ]), ',', '"', '');
            }
            fclose($out);
        }, 'pci-lite-institution-'.$institution->id.'-readiness.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

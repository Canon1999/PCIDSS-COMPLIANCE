<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Services\ComplianceScoringService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function summary(Assessment $assessment, ComplianceScoringService $scoring)
    {
        $assessment->load(['institution', 'results.control', 'evidence.control']);

        return view('reports.summary', [
            'assessment' => $assessment,
            'score' => $scoring->calculate($assessment),
        ]);
    }

    // CSV cells may be interpreted as spreadsheet formulas even when quoted.
    private function safeCell(mixed $value): string
    {
        $text = (string) $value;
        return preg_match('/^\s*[=+@-]|^[\x00-\x1f]/u', $text) ? "'".$text : $text;
    }

    public function csv(Assessment $assessment, ComplianceScoringService $scoring): StreamedResponse
    {
        $assessment->load(['institution', 'results.control']);
        $score = $scoring->calculate($assessment);
        $filename = 'pci-lite-assessment-'.$assessment->id.'.csv';
        $rows = $score['legacy']
            ? $assessment->results->filter(fn ($r) => $r->control !== null)->map(fn ($r) => [
                'control' => $r->control, 'result' => $r, 'reported' => $r->status,
                'effective' => 'Legacy — unverified', 'evidence' => null,
            ])
            : $score['rows'];

        return response()->streamDownload(function () use ($assessment, $rows, $score) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Requirement', 'Control', 'Title', 'Reported status', 'Effective status', 'Notes',
                'Framework', 'Reviewed evidence count', 'Remediation owner', 'Due date', 'Remediation action', 'Coverage percent',
                'Readiness percent', 'Checklist decisions complete'], ',', '"', '');
            foreach ($rows as $row) {
                $control = $row['control'];
                $result = $row['result'];
                $values = [
                    $control->requirement_number, $control->control_code, $control->title,
                    $row['reported'], $row['effective'], $result?->notes,
                    $assessment->framework_version, $row['evidence'], $result?->remediation_owner,
                    $result?->remediation_due_on?->format('Y-m-d'), $result?->remediation_action,
                    $score['coverage'], $score['legacy'] ? null : $score['score'], $score['complete'] ? 'Yes' : 'No',
                ];
                fputcsv($out, array_map($this->safeCell(...), $values), ',', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }
}

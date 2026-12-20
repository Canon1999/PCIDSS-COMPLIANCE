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

    public function csv(Assessment $assessment): StreamedResponse
    {
        $assessment->load(['institution', 'results.control']);
        $filename = 'pci-lite-assessment-'.$assessment->id.'.csv';

        return response()->streamDownload(function () use ($assessment) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Requirement', 'Control', 'Title', 'Status', 'Notes']);
            foreach ($assessment->results as $result) {
                fputcsv($out, [
                    $result->control->requirement_number,
                    $result->control->control_code,
                    $result->control->title,
                    $result->status,
                    $result->notes,
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}

<?php

namespace App\Auth;

enum Permission: string
{
    case ViewWorkspace = 'workspace.view';
    case ManageInstitutions = 'institutions.manage';
    case WriteAssessments = 'assessments.write';
    case DeleteAssessments = 'assessments.delete';
    case UploadEvidence = 'evidence.upload';
    case DownloadEvidence = 'evidence.download';
    case ReviewEvidence = 'evidence.review';
    case DeleteEvidence = 'evidence.delete';
    case ExportReports = 'reports.export';
}

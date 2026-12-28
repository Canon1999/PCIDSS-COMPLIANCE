<?php

namespace App\Auth;

enum Permission: string
{
    case ViewWorkspace = 'workspace.view';
    case ManageInstitutions = 'institutions.manage';
    case RequestAccessChanges = 'access.request';
    case WriteAssessments = 'assessments.write';
    case DeleteAssessments = 'assessments.delete';
    case UploadEvidence = 'evidence.upload';
    case DownloadEvidence = 'evidence.download';
    case ReviewEvidence = 'evidence.review';
    case DeleteEvidence = 'evidence.delete';
    case ManageRemediation = 'remediation.manage';
    case WorkRemediation = 'remediation.work';
    case VerifyRemediation = 'remediation.verify';
    case ExportReports = 'reports.export';
}

<?php

namespace App\Auth;

enum Role: string
{
    case Administrator = 'administrator';
    case Assessor = 'assessor';
    case Reviewer = 'reviewer';
    case Viewer = 'viewer';

    public function permissions(): array
    {
        return match ($this) {
            // Explicit grants: adding a new permission does not automatically grant it.
            self::Administrator => [
                Permission::ViewWorkspace, Permission::ManageInstitutions, Permission::RequestAccessChanges,
                Permission::WriteAssessments, Permission::DeleteAssessments,
                Permission::UploadEvidence, Permission::DownloadEvidence,
                Permission::ReviewEvidence, Permission::DeleteEvidence,
                Permission::ManageRemediation,
                Permission::WorkRemediation,
                Permission::VerifyRemediation,
                Permission::ExportReports,
            ],
            self::Assessor => [
                Permission::ViewWorkspace, Permission::WriteAssessments,
                Permission::UploadEvidence,
                Permission::WorkRemediation,
            ],
            self::Reviewer => [
                Permission::ViewWorkspace, Permission::DownloadEvidence,
                Permission::ReviewEvidence, Permission::VerifyRemediation,
                Permission::ExportReports,
            ],
            self::Viewer => [Permission::ViewWorkspace],
        };
    }

    public static function permits(?string $role, Permission $permission): bool
    {
        $resolved = $role === null ? null : self::tryFrom($role);

        return $resolved !== null && in_array($permission, $resolved->permissions(), true);
    }
}

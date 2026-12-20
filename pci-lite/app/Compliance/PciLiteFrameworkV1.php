<?php

namespace App\Compliance;

/**
 * Frozen original PCI-Lite readiness checklist, not the PCI SSC assessment instrument.
 * Map to requirement families only; IDs are local, not official sub-requirement IDs.
 */
final class PciLiteFrameworkV1
{
    public const VERSION = 'pci-lite-4.0.1-v1';
    public const LEGACY = 'legacy-demo';
    public const COUNT = 36;
    public const SOURCE = 'https://www.pcisecuritystandards.org/document_library/';

    public const GROUPS = [
        1 => ['Network boundaries', [
            ['Network inventory and data flows', 'Compare current diagrams to in-scope systems and payment data flows.', 'Reconcile diagrams with the inventory and document boundaries.'],
            ['Traffic rules and segmentation', 'Inspect approved network rules and test isolation of scoped systems.', 'Restrict flows to approved business needs and test segmentation.'],
            ['Network rule change oversight', 'Sample rule approvals, periodic review and removal of obsolete rules.', 'Assign rule owners and a recurring review schedule.'],
        ]],
        2 => ['Secure configurations', [
            ['Configuration baselines', 'Compare representative systems to approved hardening baselines.', 'Define hardening standards and remediate baseline deviations.'],
            ['Default settings and services', 'Check for default credentials and unnecessary active services without collecting passwords.', 'Replace defaults and disable unnecessary services.'],
            ['Configuration drift', 'Examine change records and monitoring for configuration drift.', 'Schedule configuration checks and correct unauthorized changes.'],
        ]],
        3 => ['Stored payment data', [
            ['Storage inventory and minimization', 'Verify documented data locations and deletion schedules using redacted records.', 'Remove unnecessary stored data and establish approved retention.'],
            ['Sensitive authentication data handling', 'Examine processing design and deletion verification without collecting actual sensitive authentication data.', 'Prevent prohibited post-authorization storage and validate deletion.'],
            ['Encryption and key custody', 'Inspect redacted encryption settings and key management procedures.', 'Protect stored account data and separate key access from data access.'],
        ]],
        4 => ['Data transmission security', [
            ['Payment transmission paths', 'Identify external transmission channels and inspect encryption configuration.', 'Inventory channels and enforce protected transport.'],
            ['Certificates and protocol settings', 'Review certificate validity and secure transport configurations.', 'Renew certificates and disable weak protocols.'],
            ['Unapproved communication channels', 'Review policies and samples for unauthorized transmission of payment data.', 'Restrict sensitive data to approved secure channels.'],
        ]],
        5 => ['Malware defense', [
            ['Malware protection coverage', 'Verify protection or documented applicability for sampled components.', 'Close endpoint coverage gaps and document exceptions.'],
            ['Detection and response', 'Review update status, alerts and incident handling records.', 'Enable monitoring, updates and alert escalation.'],
            ['Phishing protection', 'Inspect preventive controls and staff reporting arrangements.', 'Improve phishing prevention and reporting processes.'],
        ]],
        6 => ['Secure software and changes', [
            ['Vulnerability and patch tracking', 'Sample vulnerability triage, patch records and overdue fixes.', 'Prioritize identified vulnerabilities and track patch deadlines.'],
            ['Secure development practices', 'Inspect secure design, review and testing records where development is applicable.', 'Integrate secure review and testing into release workflows.'],
            ['Change and payment-page protection', 'Inspect production approvals and protections for applicable payment pages.', 'Establish controlled releases and payment-page safeguards.'],
        ]],
        7 => ['Access authorization', [
            ['Least privilege and roles', 'Compare granted permissions with approved job responsibilities.', 'Define role permissions and remove excess access.'],
            ['Account provisioning approvals', 'Sample access requests, approvals and removals.', 'Implement documented access approval and revocation.'],
            ['Periodic access review', 'Check review records for user and service privileges.', 'Schedule and record access recertification.'],
        ]],
        8 => ['Identity and authentication', [
            ['Named identities and lifecycle', 'Review named account inventory and lifecycle controls.', 'Assign individual identities and disable obsolete accounts.'],
            ['Authentication strength', 'Inspect authentication settings and MFA coverage without collecting secrets.', 'Enforce appropriate authentication factors and session controls.'],
            ['Service and privileged accounts', 'Review privileged and non-human account management procedures.', 'Constrain service-account use and manage credentials securely.'],
        ]],
        9 => ['Physical safeguards', [
            ['Restricted facilities', 'Inspect physical access procedures and representative access records.', 'Restrict entry and document authorization.'],
            ['Media handling', 'Review media inventory, movement and destruction records.', 'Control physical media custody and verified disposal.'],
            ['Payment devices', 'Review applicable device inventory, inspection and tamper-response records.', 'Maintain device inspection and response procedures.'],
        ]],
        10 => ['Monitoring and auditability', [
            ['Security event coverage', 'Sample logging of relevant security and administrative activity.', 'Close event coverage gaps and preserve attribution.'],
            ['Log integrity and retention', 'Examine restricted access, log protection and retention arrangements.', 'Protect log storage and enforce approved retention.'],
            ['Alert review and time consistency', 'Inspect log review, alert response and time synchronization.', 'Assign alert owners and monitor time sources.'],
        ]],
        11 => ['Security testing', [
            ['Vulnerability testing', 'Review scan scope, results and verified corrective actions.', 'Schedule appropriate scans and resolve findings.'],
            ['Penetration and segmentation testing', 'Examine authorized testing plans, scope and retest results.', 'Arrange scoped testing and validate corrective actions.'],
            ['Change and intrusion detection', 'Review monitoring coverage and evidence of alert investigation.', 'Deploy and test applicable detection controls.'],
        ]],
        12 => ['Security governance', [
            ['Scope and policy ownership', 'Review approved scope, security policies and assigned ownership.', 'Document scope and accountable policy owners.'],
            ['Third-party oversight', 'Inspect responsibility matrices and service-provider verification records.', 'Track provider obligations and current assurances.'],
            ['Awareness and incident readiness', 'Review training and incident response exercise records.', 'Schedule awareness activities and incident response exercises.'],
        ]],
    ];

    public static function rows(): array
    {
        $rows = [];
        foreach (self::GROUPS as $number => [$category, $checkpoints]) {
            foreach ($checkpoints as $index => [$title, $description, $recommendation]) {
                $rows[] = [
                    'framework_version' => self::VERSION,
                    'requirement_number' => $number,
                    'control_code' => sprintf('PL401-R%02d-%02d', $number, $index + 1),
                    'title' => $title, 'description' => $description, 'category' => $category,
                    'recommendation' => $recommendation,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        return $rows;
    }
}

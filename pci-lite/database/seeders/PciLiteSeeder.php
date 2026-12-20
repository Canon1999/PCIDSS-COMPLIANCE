<?php

namespace Database\Seeders;

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Institution;
use App\Models\PciControl;
use Illuminate\Database\Seeder;

class PciLiteSeeder extends Seeder
{
    public function run(): void
    {
        $requirements = [
            1 => 'Install and maintain network security controls',
            2 => 'Apply secure configurations to all system components',
            3 => 'Protect stored account data',
            4 => 'Protect account data in transit',
            5 => 'Protect systems and networks from malicious software',
            6 => 'Develop and maintain secure systems and software',
            7 => 'Restrict access by business need to know',
            8 => 'Identify users and authenticate access',
            9 => 'Restrict physical access to account data',
            10 => 'Log and monitor all access',
            11 => 'Test security regularly',
            12 => 'Support information security with organisational policies',
        ];

        foreach ($requirements as $number => $category) {
            for ($position = 1; $position <= 5; $position++) {
                PciControl::updateOrCreate(
                    ['control_code' => sprintf('R%02d-D%02d', $number, $position)],
                    [
                        'requirement_number' => $number,
                        'title' => "Illustrative checkpoint {$position}",
                        'description' => "Demonstrate implementation of PCI DSS requirement {$number}: {$category}. This is demo content, not official control text.",
                        'category' => $category,
                    ]
                );
            }
        }

        foreach ([
            ['name' => 'Alpha Commercial Bank', 'institution_type' => 'Commercial Bank'],
            ['name' => 'Beta Building Society', 'institution_type' => 'Building Society'],
            ['name' => 'Gamma Microfinance', 'institution_type' => 'Microfinance Institution'],
        ] as $institutionData) {
            $institution = Institution::firstOrCreate(
                ['name' => $institutionData['name']],
                array_merge($institutionData, ['status' => 'Active'])
            );
            $assessment = Assessment::firstOrCreate(
                ['institution_id' => $institution->id, 'title' => 'Annual PCI DSS Review'],
                [
                    'assessment_date' => now()->toDateString(),
                    'status' => 'In progress',
                    'summary' => 'Baseline assessment generated for MVP demonstration.',
                ]
            );

            foreach (PciControl::where('framework_version', \App\Compliance\PciLiteFrameworkV1::LEGACY)->get() as $index => $control) {
                AssessmentResult::firstOrCreate(
                    ['assessment_id' => $assessment->id, 'pci_control_id' => $control->id],
                    [
                        'status' => $index % 7 === 0 ? 'Non-compliant'
                            : ($index % 5 === 0 ? 'Partially compliant'
                                : ($index % 11 === 0 ? 'Not applicable' : 'Compliant')),
                        'notes' => $index % 7 === 0 ? 'Evidence and remediation follow-up required.' : null,
                    ]
                );
            }
        }
    }
}

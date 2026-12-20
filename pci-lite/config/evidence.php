<?php

return [
    // Application policy, not a claim of mandatory PCI DSS evidence retention.
    'retention_days' => (int) env('EVIDENCE_RETENTION_DAYS', 365),
    // Empty/missing executable is fail closed; never a production clean simulator.
    'clamav_binary' => env('EVIDENCE_CLAMAV_BINARY', '/usr/bin/clamscan'),
];

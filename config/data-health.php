<?php

// Thresholds for the data-issue checks on the Data health report (App\Health\Checks\Issues).
return [
    // Flag a billed reading using at least this many times the meter's average over its previous
    // `spike_history` bills, and at least `spike_min_increase` m³ more than that average.
    'spike_factor' => 3,
    'spike_min_increase' => 10,
    'spike_history' => 3,
    // Only bills from this many recent months are checked for unusual use.
    'recent_months' => 3,

    // Flag a meter whose last this-many bills all used no water.
    'zero_consumption_bills' => 3,

    // Flag an active, metered connection with no bill for this many completed months.
    'unbilled_months' => 2,

    // A month should be closed this many days after its reading round is done (the reading day of the next month).
    'close_grace_days' => 10,

    // Months ahead (including this one) that must have a tariff.
    'tariff_months_ahead' => 1,

    // Findings stored per check per scan; the count is always complete.
    'stored_findings_per_check' => 1000,

    // Finished scans kept for history.
    'keep_scans' => 60,

    // meter-patterns (belbur-aqua-rust): swapped digits, sustained drops and steady climbs across a meter's
    // months, run nightly before the scan (meters:find-patterns). Optional: without it, nothing is looked for.
    'meter_patterns_binary' => env('METER_PATTERNS_BINARY', base_path('bin/meter-patterns')),

    // audit-patterns (belbur-aqua-rust): staff actions worth a look (readings lowered, credits, amounts under the
    // approval limit, quick reversals, night changes), run nightly before the scan (audit:find-patterns).
    // Optional: without it, nothing is looked for.
    'audit_patterns_binary' => env('AUDIT_PATTERNS_BINARY', base_path('bin/audit-patterns')),
    // ledger-seal (belbur-aqua-rust): tamper-evident money records, nightly (ledger:seal); its fingerprint is
    // texted to the staff phones for system alerts. Optional: without it, nothing is sealed.
    'ledger_seal_binary' => env('LEDGER_SEAL_BINARY', base_path('bin/ledger-seal')),

    // meter-health (belbur-aqua-rust): a score for every installed meter and the ones to replace first, run
    // nightly (meters:health) for Water network → Meters to replace first. Optional: without it, nothing is scored.
    'meter_health_binary' => env('METER_HEALTH_BINARY', base_path('bin/meter-health')),
];

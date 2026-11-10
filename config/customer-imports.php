<?php

return [
    // Preserve the explicitly enabled synthetic-test path independently of local authorization.
    'identity_execution_enabled' => false,

    // Keep disabled until human pilot confirmation; a verified local grant is also required.
    'identity_local_enabled' => env('CUSTOMER_IDENTITY_IMPORT_ENABLED', false),

    // Stage B is separately gated and never enabled in production by default.
    'service_execution_enabled' => env('CUSTOMER_SERVICE_IMPORT_ENABLED', false),

    // Phase 1 is a bounded synchronous preview, never an operational import job.
    'max_file_kb' => 5120,
    'max_rows' => 5000,
    'max_scanned_rows' => 10000,
    'max_columns' => 32,
    'max_zip_entries' => 512,
    'max_uncompressed_bytes' => 33554432,
    'max_cell_chars' => 4096,
];

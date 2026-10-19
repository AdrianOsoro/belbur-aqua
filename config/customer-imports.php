<?php

return [
    // A.2a is test-only. No environment variable enables real imports.
    'identity_execution_enabled' => false,

    // Phase 1 is a bounded synchronous preview, never an operational import job.
    'max_file_kb' => 5120,
    'max_rows' => 5000,
    'max_scanned_rows' => 10000,
    'max_columns' => 32,
    'max_zip_entries' => 512,
    'max_uncompressed_bytes' => 33554432,
    'max_cell_chars' => 4096,
];

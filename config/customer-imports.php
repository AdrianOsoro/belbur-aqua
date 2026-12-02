<?php

return [
    // Upload and parsing limits for the customer import (CSV/XLSX readers).
    'max_file_kb' => 5120,
    'max_rows' => 5000,
    'max_scanned_rows' => 10000,
    'max_columns' => 32,
    'max_zip_entries' => 512,
    'max_uncompressed_bytes' => 33554432,
    'max_cell_chars' => 4096,

    // Which normalizer checks each row: php (the default), rust (belbur-aqua-rust's customer-import-normalizer,
    // a whole import in one run, PHP taking over if it fails), or compare (both, PHP's answer used, any
    // disagreement logged by row and field, never values).
    'normalizer' => env('CUSTOMER_IMPORT_NORMALIZER', 'php'),
    'rust_normalizer_binary' => env('CUSTOMER_IMPORT_NORMALIZER_BINARY', base_path('bin/customer-import-normalizer')),
];

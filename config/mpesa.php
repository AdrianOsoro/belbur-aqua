<?php

// M-Pesa Paybill payments. Statement import works with no settings. Automatic payments (Daraja C2B)
// stay off until the Paybill is linked to a Daraja app and these are filled in; see DEPLOYMENT.md.
return [
    'shortcode' => env('MPESA_SHORTCODE', env('BILLING_MPESA_PAYBILL')),
    'environment' => env('MPESA_ENVIRONMENT', 'sandbox'), // sandbox | production
    'consumer_key' => env('MPESA_CONSUMER_KEY'),
    'consumer_secret' => env('MPESA_CONSUMER_SECRET'),

    'c2b' => [
        // Accept payment notifications from Safaricom at /mpesa/c2b/{token}/confirmation.
        'enabled' => (bool) env('MPESA_C2B_ENABLED', false),
        // A long random secret in the callback URLs, so only Safaricom (who is given them) can post.
        'callback_token' => env('MPESA_CALLBACK_TOKEN'),
        // Optional: only accept callbacks from these addresses (Safaricom publishes its ranges).
        'allowed_ips' => array_filter(explode(',', (string) env('MPESA_ALLOWED_IPS', ''))),
        // Record matched payments straight away as the automatic account (created when first needed);
        // when off, matched payments wait on the M-Pesa page for an administrator to confirm.
        // Owner's policy (15 Nov 2026): on.
        'auto_record' => (bool) env('MPESA_C2B_AUTO_RECORD', true),
        'system_user_email' => env('MPESA_SYSTEM_USER_EMAIL', 'mpesa-automatic@belbur.invalid'),
    ],

    // fuzzy-match (belbur-aqua-rust): the customers an unmatched payment most likely belongs to, shown on the M-Pesa
    // page as suggestions, and customer records that are probably one person (data health). Run hourly 07:00-19:00
    // and at 01:40 (mpesa:find-likely-matches). Optional: without it, the page shows only its own suggestions, as before.
    'fuzzy_match_binary' => env('FUZZY_MATCH_BINARY', base_path('bin/fuzzy-match')),

    'statement' => [
        'max_file_kb' => 5120,
        'max_rows' => 10000,
        'reconciliation' => env('MPESA_RECONCILIATION', 'php'),
        'reconciler_timeout' => (int) env('MPESA_RECONCILER_TIMEOUT', 30),
        'reconciler_binary' => env('MPESA_RECONCILER_BINARY', base_path('bin/statement-reconciler')),
        // Which reader turns an uploaded statement into payments: php (the default), rust (the port in the
        // belbur-aqua-rust repo, installed by deploy/fetch-statement-reader.sh), or compare (both run,
        // PHP's answer is used, disagreements are logged). See DEPLOYMENT.md §12.
        'reader' => env('MPESA_STATEMENT_READER', 'php'),
        'rust_binary' => env('MPESA_STATEMENT_READER_BINARY', base_path('bin/statement-reader')),
    ],
];

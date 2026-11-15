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

    'statement' => [
        'max_file_kb' => 5120,
        'max_rows' => 10000,
    ],
];

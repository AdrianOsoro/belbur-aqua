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
        'allowed_ips' => array_filter(array_map('trim', explode(',', (string) env('MPESA_ALLOWED_IPS', '')))),
        // Record matched payments straight away as the automatic account (created when first needed);
        // when off, matched payments wait on the M-Pesa page for an administrator to confirm.
        // Owner's policy (15 Nov 2026): on.
        'auto_record' => (bool) env('MPESA_C2B_AUTO_RECORD', true),
        'system_user_email' => env('MPESA_SYSTEM_USER_EMAIL', 'mpesa-automatic@belbur.invalid'),
    ],

    // M-Pesa Express (Daraja "STK push"): staff send an "enter your M-Pesa PIN" prompt for an amount to the customer's phone
    // on file, from the customer's page. Off, and not shown, until switched on with every setting below and the consumer
    // key and secret above (see DEPLOYMENT.md). Needs Safaricom to approve the Daraja app for M-Pesa Express on the
    // Paybill (go-live), which gives the passkey. The payment is then filed and recorded like any other M-Pesa payment.
    'stk' => [
        'enabled' => (bool) env('MPESA_STK_ENABLED', false),
        // The Paybill the prompt pays (BusinessShortCode and PartyB): the shortcode above unless set.
        'shortcode' => env('MPESA_STK_SHORTCODE', env('MPESA_SHORTCODE', env('BILLING_MPESA_PAYBILL'))),
        'passkey' => env('MPESA_STK_PASSKEY'),
        // A long random secret (32+ characters) in the result URL, its own so a leaked C2B URL cannot post prompt
        // results and the other way round.
        'callback_token' => env('MPESA_STK_CALLBACK_TOKEN'),
        // Where Safaricom posts the result. Empty: this site's /mpesa/stk/{MPESA_STK_CALLBACK_TOKEN}/callback (APP_URL).
        'callback_url' => env('MPESA_STK_CALLBACK_URL'),
        // Optional: only accept results from these addresses. Daraja callbacks are not signed; Safaricom's advice is to
        // allow only its callback addresses (ask Daraja support for the current list). Only with the list set are paid
        // prompts recorded straight away; without it they wait on the M-Pesa page for an administrator (PayPrompts::receive()).
        'allowed_ips' => array_filter(array_map('trim', explode(',', (string) env('MPESA_STK_ALLOWED_IPS', (string) env('MPESA_ALLOWED_IPS', ''))))),
        // At most this many prompts per customer a day (and only one waiting at a time), so nobody's phone is flooded.
        'per_customer_per_day' => (int) env('MPESA_STK_PER_CUSTOMER_PER_DAY', 3),
        // Ask M-Pesa about a prompt with no answer after this many minutes; give up on it after the second figure.
        'query_after_minutes' => (int) env('MPESA_STK_QUERY_AFTER_MINUTES', 3),
        'give_up_after_minutes' => (int) env('MPESA_STK_GIVE_UP_AFTER_MINUTES', 60),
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

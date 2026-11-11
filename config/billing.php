<?php

return [
    'reconnection_fee' => '1000.00',

    // Shown on printed bills and receipts. Leave a value empty to omit that line.
    'business' => [
        'name' => env('BILLING_BUSINESS_NAME', 'Belbur Aqua Limited'),
        'address' => env('BILLING_BUSINESS_ADDRESS', ''),
        'phone' => env('BILLING_BUSINESS_PHONE', ''),
        'email' => env('BILLING_BUSINESS_EMAIL', ''),
        // M-Pesa payment instructions on bills, e.g. paybill number with the customer number as account.
        'mpesa_paybill' => env('BILLING_MPESA_PAYBILL', ''),
    ],
];

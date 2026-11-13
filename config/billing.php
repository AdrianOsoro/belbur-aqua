<?php

return [
    'reconnection_fee' => '1000.00',

    // Estimated billing for meters that could not be read (Billing run → Estimate). The estimate is
    // the meter's average use over its last `history_bills` bills from actual readings; a meter may be
    // estimated at most `max_consecutive` months in a row before it must be read.
    // Day of the month from which that month's meter-reading round counts as done: from then on its
    // missing readings can be estimated all at once and the month can be closed (app/Support/ReadingRound.php).
    'reading_cutoff_day' => (int) env('BILLING_READING_CUTOFF_DAY', 25),

    'estimation' => [
        'history_bills' => (int) env('BILLING_ESTIMATE_HISTORY_BILLS', 3),
        'max_consecutive' => (int) env('BILLING_ESTIMATE_MAX_CONSECUTIVE', 2),
    ],

    // Collections (business rules decided 2026-11-12: no late penalty, reminders only).
    'collections' => [
        // A customer is due for disconnection when water arrears have been overdue this long...
        'disconnect_after_days' => (int) env('BILLING_DISCONNECT_AFTER_DAYS', 30),
        // ...and add up to at least this much.
        'disconnect_min_arrears' => env('BILLING_DISCONNECT_MIN_ARREARS', '1000.00'),
        // Send one reminder when a bill is this many days overdue.
        'reminder_after_days' => (int) env('BILLING_REMINDER_AFTER_DAYS', 7),
        // No reminder for less than this overdue (a reminder threatened disconnection over KES 0.51).
        'reminder_min_amount' => (string) env('BILLING_REMINDER_MIN_AMOUNT', '100.00'),
        // A disconnection warning is not sent again within this many days of one that went out.
        'rewarn_after_days' => (int) env('BILLING_REWARN_AFTER_DAYS', 30),
        // Only bills that passed that point within this many days are reminded, so going live does
        // not message every old debt at once (older debt gets the disconnection warning instead).
        // Days after the disconnection warning text before a customer still due is put on the field job
        // list automatically. 0 leaves it to the administrator (Disconnections → Send to field).
        'auto_field_after_days' => (int) env('BILLING_AUTO_FIELD_AFTER_DAYS', 0),
        'reminder_window_days' => (int) env('BILLING_REMINDER_WINDOW_DAYS', 30),
    ],

    // Shown on printed bills and receipts. Leave a value empty to omit that line.
    'business' => [
        'name' => env('BILLING_BUSINESS_NAME', 'Belbur Aqua Limited'),
        'address' => env('BILLING_BUSINESS_ADDRESS', ''),
        'phone' => env('BILLING_BUSINESS_PHONE', ''),
        'email' => env('BILLING_BUSINESS_EMAIL', ''),
        // M-Pesa payment instructions on bills and texts. Belbur collects through KCB's Paybill (522533)
        // into one bank account, so every customer pays to the same account number; leave the account
        // empty only with a Paybill of Belbur's own, where the customer number is the account.
        'mpesa_paybill' => env('BILLING_MPESA_PAYBILL', ''),
        'mpesa_account' => env('BILLING_MPESA_ACCOUNT', ''),
        // Shown on printed bills, receipts and statements.
        'kra_pin' => env('BILLING_KRA_PIN', ''),
        'slogan' => env('BILLING_SLOGAN', ''),
    ],
];

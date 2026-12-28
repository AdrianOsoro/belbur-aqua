<?php

return [
    'reconnection_fee' => '1000.00',
    // Reconnections run themselves (owner's policy, 15 Nov 2026): a disconnected customer who pays after the
    // disconnection and owes no overdue water gets a reconnection request (the fee is charged); once the fee
    // is paid too it is approved and an urgent field job raised. Staff only confirm the water is back on.
    'reconnection_automatic' => (bool) env('BILLING_RECONNECTION_AUTOMATIC', true),

    // Estimated billing for meters that could not be read (Billing run → Estimate). The estimate is
    // the meter's average use over its last `history_bills` bills from actual readings; a meter may be
    // estimated at most `max_consecutive` months in a row before it must be read.
    // Day of the month from which that month's meter-reading round counts as done: from then on its
    // missing readings can be estimated all at once and the month can be closed (app/Support/ReadingRound.php).
    'reading_cutoff_day' => (int) env('BILLING_READING_CUTOFF_DAY', 25),

    // A bill held because its reading looks wrong goes back to the meter agent to read again (a "Read again"
    // list on their phone); the check closes the job with what the dial showed.
    // A write-off, refund or payment reversal/move of at least this much (KES) waits for the other
    // administrator to approve it. 0 turns the check off; with only one active administrator it never applies.
    'approval_threshold' => env('BILLING_APPROVAL_THRESHOLD', '5000.00'),

    'reread_flagged' => (bool) env('BILLING_REREAD_FLAGGED', true),

    'estimation' => [
        // Estimate all works this many seconds at a time, then lets other background jobs through.
        'part_seconds' => 60,
        'history_bills' => (int) env('BILLING_ESTIMATE_HISTORY_BILLS', 3),
        'max_consecutive' => (int) env('BILLING_ESTIMATE_MAX_CONSECUTIVE', 2),
        // Bill the meters still unread this many days after the reading day on estimates, automatically
        // (billing:month-end). 0 leaves it to the administrator (Billing run → Estimate all).
        // Owner's choice (15 Nov 2026): 3 days, so the agent can finish late meters first.
        'auto_after_days' => (int) env('BILLING_ESTIMATE_AUTO_AFTER_DAYS', 3),
        // Adjust an estimate by how this month's read meters in its zone compare with their usual use
        // (ZoneAdjustment; owner's choice, 3 Dec 2026): only with at least zone_min_meters read there, by at most
        // zone_max_change percent either way.
        'zone_adjustment' => (bool) env('BILLING_ESTIMATE_ZONE_ADJUSTMENT', true),
        'zone_min_meters' => (int) env('BILLING_ESTIMATE_ZONE_MIN_METERS', 10),
        'zone_max_change' => (int) env('BILLING_ESTIMATE_ZONE_MAX_CHANGE', 30),
        // estimate-checker checks the estimates made from this instant (UTC) on: the rules as they are now came in
        // with the zone adjustment (merged 3 Dec 2026, 01:12 UTC), and older estimates were made under earlier ones.
        'check_since' => env('BILLING_ESTIMATE_CHECK_SINCE', '2026-12-04T00:00:00Z'),
    ],
    // Close a finished month this many days after the reading day, automatically, once every meter is billed and
    // no bill text waits for review. 0 leaves it to the administrator (Billing run → Close month).
    // Owner's choice (15 Nov 2026): 7 days, a week after estimating to approve held texts and fix misreads.
    'auto_close_after_days' => (int) env('BILLING_AUTO_CLOSE_AFTER_DAYS', 7),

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
        // Owner's policy (15 Nov 2026): 3 days.
        'auto_field_after_days' => (int) env('BILLING_AUTO_FIELD_AFTER_DAYS', 3),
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
        // Add "#" and the customer's number to that account (8104670#CUS0042), so each payment says who paid.
        // KCB documents "<till>#<reference>" for Paybill 522533 (ke.kcbgroup.com, Lipa Karo guide); confirm with
        // KCB that the reference reaches the statement, and turn off if a payment with it is ever refused.
        // Off, customers type the account alone; imports then match by the payer's phone and earlier payments,
        // and staff choose the rest (a "#number" a customer still types is matched all the same).
        'mpesa_account_reference' => (bool) env('BILLING_MPESA_ACCOUNT_REFERENCE', true),
        // Optional second Paybill, Belbur's own, offered beside the one above: customers may use either. The account there
        // is the customer number. Bills show both; texts name one (the first), to stay short.
        'mpesa_own_paybill' => env('BILLING_MPESA_OWN_PAYBILL', ''),
        // Put Belbur's own first: marked "recommended" on bills, and the one named in texts.
        'mpesa_own_first' => (bool) env('BILLING_MPESA_OWN_FIRST', false),
        // Shown on printed bills, receipts and statements.
        'kra_pin' => env('BILLING_KRA_PIN', ''),
        'slogan' => env('BILLING_SLOGAN', ''),
    ],

    // Bills per printed part when printing a whole month (billing run → Print all bills): each part is its own
    // document, so a phone or an old computer is never handed every bill at once.
    'print_part' => (int) env('BILLING_PRINT_PART', 150),

    // bill-checker (belbur-aqua-rust): works every bill out again on its own, nightly (billing:check), for the
    // data health page. Optional: without it, nothing is checked.
    'bill_checker_binary' => env('BILL_CHECKER_BINARY', base_path('bin/bill-checker')),

    // estimate-checker (belbur-aqua-rust): works every estimated reading out again from the meter's history,
    // nightly (billing:check-estimates), for the data health page. Optional: without it, nothing is checked.
    'estimate_checker_binary' => env('ESTIMATE_CHECKER_BINARY', base_path('bin/estimate-checker')),

    // allocation-checker (belbur-aqua-rust): replays every customer's payments and the order they were spread over
    // the charges, nightly (billing:check-allocations), for the data health page. Optional. It checks customers
    // whose money is all from this instant (UTC) on: the order rule as it is now came in on 28 Nov 2026.
    'allocation_checker_binary' => env('ALLOCATION_CHECKER_BINARY', base_path('bin/allocation-checker')),
    'allocation_check_since' => env('BILLING_ALLOCATION_CHECK_SINCE', '2026-11-29T00:00:00Z'),

    // collection-priority (belbur-aqua-rust): who to call first among the customers due for disconnection,
    // with the reasons, each morning (collections:prioritise). Optional: without it, the list is by amount.
    'collection_priority_binary' => env('COLLECTION_PRIORITY_BINARY', base_path('bin/collection-priority')),

    // bill-review (belbur-aqua-rust): ranks the month's bills by what is at stake if they are wrong, with the
    // reasons, so the office checks the riskiest before bill texts go out (billing:review-bills, nightly and after
    // estimating). Optional: without it, the billing run and Bill texts are as before.
    'bill_review_binary' => env('BILL_REVIEW_BINARY', base_path('bin/bill-review')),

    // Typst (a typesetter written in Rust), for a month's bills as one PDF made on the server. Optional: without
    // it, bills are printed from the browser in parts, as before (deploy/fetch-typst.sh installs it).
    'typst_binary' => env('TYPST_BINARY', base_path('bin/typst')),

    // report-xlsx (belbur-aqua-rust): Excel workbooks of reports (Download Excel beside the CSV buttons).
    // Optional: without it, the button is not shown and the CSV works as before.
    'report_xlsx_binary' => env('REPORT_XLSX_BINARY', base_path('bin/report-xlsx')),
    // Receipts anyone can check: a QR code on each receipt with an Ed25519 signature over its facts, checked on
    // the public /verify page in the browser (App\Support\ReceiptSignature). `key` is the secret: make one with
    // `php artisan receipts:make-key`; without it receipts print as before, with no QR code. After changing the
    // key, list the old public key under `retired_public_keys` (comma-separated) so receipts already printed
    // still check. `verify_binary`: receipt-verify (belbur-aqua-rust), the same check for staff and auditors.
    'receipt_signing' => [
        'key' => env('RECEIPT_SIGNING_KEY'),
        'retired_public_keys' => env('RECEIPT_RETIRED_PUBLIC_KEYS', ''),
        'verify_binary' => env('RECEIPT_VERIFY_BINARY', base_path('bin/receipt-verify')),
    ],
];

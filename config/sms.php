<?php

// Customer text messages. Without Africa's Talking credentials, messages are recorded as "logged"
// (visible on Administration → Messages) instead of being sent.
return [
    'driver' => env('SMS_DRIVER', env('AFRICASTALKING_API_KEY') ? 'africastalking' : 'log'),

    'africastalking' => [
        'username' => env('AFRICASTALKING_USERNAME', 'sandbox'),
        'api_key' => env('AFRICASTALKING_API_KEY'),
        // Registered sender ID (alphanumeric), or empty for the shared short code.
        'from' => env('AFRICASTALKING_FROM'),
        'sandbox' => env('AFRICASTALKING_SANDBOX', env('AFRICASTALKING_USERNAME', 'sandbox') === 'sandbox'),
    ],

    // Safety switches, also on Administration → Settings → Text messages (app/Sms/SendingControls.php).
    // paused: nothing goes out; held texts are sent from Messages once turned off.
    // daily_limit: most texts handed to Africa's Talking per day (0 = no limit); the rest wait as paused.
    // test_mode: only the staff phones in test_numbers (comma-separated) get real texts; the rest are logged.
    'paused' => (bool) env('SMS_PAUSED', false),
    'daily_limit' => (int) env('SMS_DAILY_LIMIT', 0),
    'test_mode' => (bool) env('SMS_TEST_MODE', false),
    'test_numbers' => (string) env('SMS_TEST_NUMBERS', ''),

    // Bill texts wait on the billing run for an administrator to review, edit or skip, then send all
    // (as with the SMS_Review sheet). Set to false to send each bill text as soon as the bill exists.
    'bill_review' => (bool) env('SMS_BILL_REVIEW', true),
    // With review on, hold only the bill texts worth checking (estimated; unusually high, low or zero use; an agent's
    // reading with no photo; a first bill; a corrected bill). A normal bill texts the customer as soon as it is
    // issued (owner's policy, 15 Nov 2026).
    'bill_review_flagged_only' => (bool) env('SMS_BILL_REVIEW_FLAGGED_ONLY', true),

    // Message wording. Keep to plain characters: one character such as ³, → or an emoji makes every
    // part of the message hold 70 characters instead of 160, roughly doubling the cost. Each is written to
    // fit 2 SMS parts (306 characters) with long figures; CustomerNotifications drops "Queries" and then the
    // name when a text would still run over (owner, 15 Nov 2026: every customer text in 2 parts).
    // {name} is the customer's first name. {pay} is "Paybill 522533, Account 8104670#CUS0042"
    // (config/billing.php → business).
    'templates' => [
        'bill_issued' => '{name}, Belbur Aqua {month} water bill{estimated}: meter {meter} read {curr} (last {prev}), used {used} m3. '
            .'Bill KES {bill}{paid}. {balance}. Pay by {due} to M-Pesa {pay}. Queries: {phone}',
        'payment_received' => '{name}, Belbur Aqua received your payment of KES {amount} (ref {ref}, {date}). Your balance is now KES {balance}. Thank you.',
        'overdue_reminder' => '{name}, your Belbur Aqua {month} water bill has KES {outstanding} unpaid, which was due {due}. Pay to M-Pesa {pay} to avoid disconnection. Queries: {phone}',
        'arrangement_agreed' => '{name}, your Belbur Aqua payment plan is agreed: KES {total} in {count} instalments, the first KES {amount} due {first_due}, plus new bills. Pay to M-Pesa {pay}. Queries: {phone}',
        'instalment_reminder' => '{name}, your Belbur Aqua plan instalment of KES {amount} is due {due}. Pay to M-Pesa {pay} to keep your plan. Queries: {phone}',
        'missed_reading' => '{name}, Belbur Aqua could not read your water meter ({reason}). Please give us access, or text a clear photo of the meter to {phone}, so your bill is not estimated.',
        'interruption_notice' => '{name}, Belbur Aqua: water to {zones} will be off from {start}{until} for {cause}. Sorry for the inconvenience. Queries: {phone}',
        'supply_restored' => '{name}, Belbur Aqua: water to {zones} is back on. Thank you for your patience. Queries: {phone}',
        // {by}: when the customer goes on the disconnection list; {fee}: the reconnection fee.
        'disconnection_warning' => '{name}, KES {arrears} on your Belbur Aqua water account is overdue since {since}. Pay by {by} to M-Pesa {pay} to avoid disconnection and a KES {fee} reconnection fee. Queries: {phone}',
    ],

    // Customers texting in (Africa's Talking incoming-message callback): BAL replies with the balance.
    // Off until set; then point Africa's Talking at https://<site>/sms/inbound/<token>.
    'inbound_token' => env('SMS_INBOUND_TOKEN'),

    // Warn on the dashboard when the Africa's Talking credit falls below this (KES).
    'low_balance' => env('SMS_LOW_BALANCE', '500'),

    // Which messages are sent automatically.
    'send' => [
        'bill_issued' => (bool) env('SMS_SEND_BILL_ISSUED', true),
        'payment_received' => (bool) env('SMS_SEND_PAYMENT_RECEIVED', true),
        'overdue_reminder' => (bool) env('SMS_SEND_OVERDUE_REMINDER', true),
        'disconnection_warning' => (bool) env('SMS_SEND_DISCONNECTION_WARNING', true),
        'arrangement_agreed' => (bool) env('SMS_SEND_ARRANGEMENT_AGREED', true),
        'interruption_notice' => (bool) env('SMS_SEND_INTERRUPTION_NOTICE', true),
        'missed_reading' => (bool) env('SMS_SEND_MISSED_READING', true),
        'supply_restored' => (bool) env('SMS_SEND_SUPPLY_RESTORED', true),
        'instalment_reminder' => (bool) env('SMS_SEND_INSTALMENT_REMINDER', true),
    ],
];

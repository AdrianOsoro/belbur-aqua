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
    // An announcement to customers who share a phone (a landlord's, a family's) goes to it once when the text is the
    // same for each; a text naming the customer or their balance still goes to each account (SendSmsCampaign).
    'announcements_once_per_phone' => (bool) env('SMS_ANNOUNCEMENTS_ONCE_PER_PHONE', true),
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
    // {name} is the customer's first name; in a text with {pay}, with their number: "Mary (customer no. 10231)". {pay} is "Paybill 522533, Account 8104670#CUS0042"
    // (config/billing.php → business).
    'templates' => [
        // Every text opens "Belbur Aqua: {name}," so customers learn to trust that opening (fake M-Pesa payment
        // texts are common) and know at once who it is from (UX copy review, 16 Nov 2026).
        // {reading}: "Meter 2310 read 1245 (last 1233), used 12 m3." or, for an estimate, "Meter 2310 was not read: estimated use 5.2 m3."
        // (An estimated bill once said the meter "read 44.41" when nobody had read it.) With nothing to pay, the "Pay by" sentence goes.
        'bill_issued' => 'Belbur Aqua: {name}, here is your {month} water bill{estimated}. {reading} '
            .'Bill KES {bill}{paid}. {balance}. Pay by {due} to M-Pesa {pay}. Statement: {statement} Queries: {phone}',
        // {balance_text}: "You now owe KES 1,250", "Your account is fully paid" or "You have KES 500.00 credit".
        // {ref}: how it was paid and its reference, "M-Pesa UKS7Q2B9XZ" or "cash" ("ref Cash" read oddly).
        'payment_received' => 'Belbur Aqua: {name}, we received your payment of KES {amount} ({ref}, {date}). {balance_text}. Thank you.',
        // The first reminder: disconnection comes only after 30 days and a separate warning, so it "can" happen.
        'overdue_reminder' => 'Belbur Aqua: {name}, KES {outstanding} of your {month} water bill was due on {due} and is still unpaid. Please pay to M-Pesa {pay}. Unpaid bills can lead to disconnection. Queries: {phone}',
        'arrangement_agreed' => 'Belbur Aqua: {name}, your payment plan is agreed: KES {total} in {count} instalments, the first KES {amount} due {first_due}. Keep paying new bills too. Pay to M-Pesa {pay}. Queries: {phone}',
        'instalment_reminder' => 'Belbur Aqua: {name}, your payment plan instalment of KES {amount} is due on {due}. Pay to M-Pesa {pay} to keep your plan. Queries: {phone}',
        // (A photo cannot be sent by SMS on ordinary plans: asking for one by text could not be done.)
        // (One SMS part: 160 characters with a long first name.)
        'leak_alert' => 'Belbur Aqua: {name}, you used {used} m3 in {month}, far more than your usual {usual} m3. Please check taps, tanks and pipes for a leak. Queries: {phone}',
        // {reason}: what we ask of the customer for that reason (MissedReading::CUSTOMER_ASKS), not the agent's own
        // words: "(customer refused access)" went to that customer, and "dangerous dog" was answered "let us in".
        'missed_reading' => 'Belbur Aqua: {name}, we could not read your meter. {reason} so your bill is not estimated. Queries: {phone}',
        'interruption_notice' => 'Belbur Aqua: {name}, water to {zones} will be off from {start}{until} for {cause}. Queries: {phone}',
        'interruption_called_off' => 'Belbur Aqua: {name}, the planned water interruption will not go ahead. Queries: {phone}',
        // Air in the pipes can keep taps dry for a while after a repair: say what to do then.
        'supply_restored' => 'Belbur Aqua: {name}, water to {zones} is back on. If your tap is still dry after 2 hours, tell us. Queries: {phone}',
        // {by}: when the customer goes on the disconnection list; {fee}: the reconnection fee.
        // The date is in the sentence that stays when no Paybill is set (the {pay} sentence is then removed).
        'disconnection_warning' => 'Belbur Aqua: {name}, KES {arrears} on your water account has been overdue since {since}. Pay to M-Pesa {pay} to keep your water on. If it is still unpaid on {by}, we disconnect, and reconnecting costs KES {fee}. Queries: {phone}',
    ],

    // Each customer's own statement link (/s/<token>, App\Services\StatementLinks) in the bill and receipt texts,
    // through {statement}. Off by default: while off, the words around {statement} up to it (from the last full stop)
    // are left out, so the texts read as before. A link is also left out of any text it would make cost an extra part
    // (measured on 402 bills, 4 Dec 2026: most bill texts have room; 1-part receipts never do, so the receipt text has
    // no {statement} by default). url: a shorter address for the links, e.g. https://bba.ke; empty: APP_URL.
    'statement_links' => [
        'enabled' => (bool) env('SMS_STATEMENT_LINKS', false),
        'url' => (string) env('STATEMENT_LINK_URL', ''),
    ],

    // Customers texting in (Africa's Talking incoming-message callback): BAL replies with the balance.
    // Off until set; then point Africa's Talking at https://<site>/sms/inbound/<token>.
    'inbound_token' => env('SMS_INBOUND_TOKEN'),

    // Warn on the dashboard when the Africa's Talking credit falls below this (KES).
    'low_balance' => env('SMS_LOW_BALANCE', '500'),
    // What one SMS part costs (KES, as Africa's Talking charges it), for the cost shown before a message is sent.
    // Unset: only the number of parts is shown.
    'price_per_part' => env('SMS_PRICE_PER_PART'),

    // Which messages are sent automatically.
    'send' => [
        'bill_issued' => (bool) env('SMS_SEND_BILL_ISSUED', true),
        'payment_received' => (bool) env('SMS_SEND_PAYMENT_RECEIVED', true),
        'overdue_reminder' => (bool) env('SMS_SEND_OVERDUE_REMINDER', true),
        'disconnection_warning' => (bool) env('SMS_SEND_DISCONNECTION_WARNING', true),
        'arrangement_agreed' => (bool) env('SMS_SEND_ARRANGEMENT_AGREED', true),
        'interruption_notice' => (bool) env('SMS_SEND_INTERRUPTION_NOTICE', true),
        'missed_reading' => (bool) env('SMS_SEND_MISSED_READING', true),
        // Off by default (owner, Dec 2026): staff decide first. A bill with use far above usual has its text held
        // in Bill texts to approve with the reason (and ranked by bill-review when installed), so staff can call.
        'leak_alert' => (bool) env('SMS_SEND_LEAK_ALERT', false),
        'interruption_called_off' => (bool) env('SMS_SEND_INTERRUPTION_CALLED_OFF', true),
        'supply_restored' => (bool) env('SMS_SEND_SUPPLY_RESTORED', true),
        'instalment_reminder' => (bool) env('SMS_SEND_INSTALMENT_REMINDER', true),
    ],
];

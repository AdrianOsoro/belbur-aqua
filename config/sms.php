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

    // Bill texts wait on the billing run for an administrator to review, edit or skip, then send all
    // (as with the SMS_Review sheet). Set to false to send each bill text as soon as the bill exists.
    'bill_review' => (bool) env('SMS_BILL_REVIEW', true),

    // Message wording. Keep to plain characters: one character such as ³, → or an emoji makes every
    // part of the message hold 70 characters instead of 160, roughly doubling the cost.
    // {pay} is "Paybill 522533, Account 8104670" (config/billing.php → business).
    'templates' => [
        'bill_issued' => "Dear {name}, your Belbur Aqua water bill for {month} is ready{estimated}.\n"
            ."Meter {meter}: Prev {prev} m3 -> Curr {curr} m3 | Used {used} m3\n"
            ."Charge: KES {charge} | Standing fee: KES {standing} | Bill: KES {bill}\n"
            ."Arrears: KES {arrears} | TOTAL DUE: KES {total}\n"
            ."Pay via M-Pesa: {pay}\n"
            .'Due date: {due}. Queries: {phone}',
        'payment_received' => 'Dear {name}, payment of KES {amount} received (Ref: {ref}, {date}). New balance: KES {balance}. Thank you - Belbur Aqua.',
        'overdue_reminder' => 'Dear {name}, your {month} water bill has KES {outstanding} unpaid, due {due}. Please pay via M-Pesa {pay} to avoid disconnection. Queries: {phone}.',
        'disconnection_warning' => 'Dear {name}, your Belbur Aqua account has an outstanding balance of KES {arrears}, overdue since {since}. To avoid disconnection, please pay via M-Pesa {pay} promptly. Queries: {phone}.',
    ],

    // Which messages are sent automatically.
    'send' => [
        'bill_issued' => (bool) env('SMS_SEND_BILL_ISSUED', true),
        'payment_received' => (bool) env('SMS_SEND_PAYMENT_RECEIVED', true),
        'overdue_reminder' => (bool) env('SMS_SEND_OVERDUE_REMINDER', true),
        'disconnection_warning' => (bool) env('SMS_SEND_DISCONNECTION_WARNING', true),
    ],
];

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

    // Which messages are sent automatically.
    'send' => [
        'bill_issued' => (bool) env('SMS_SEND_BILL_ISSUED', true),
        'payment_received' => (bool) env('SMS_SEND_PAYMENT_RECEIVED', true),
        'overdue_reminder' => (bool) env('SMS_SEND_OVERDUE_REMINDER', true),
        'disconnection_warning' => (bool) env('SMS_SEND_DISCONNECTION_WARNING', true),
    ],
];

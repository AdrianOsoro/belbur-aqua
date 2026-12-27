<?php

// Automatic payments through KCB: its Buni gateway posts each payment into the collection account here as it happens
// (Instant Payment Notification). Off until KCB has approved it and these are filled in; see DEPLOYMENT.md §12.
// It works beside M-Pesa's own Daraja (config/mpesa.php): either, both or neither can be on.
return [
    // Accept KCB's notifications at /kcb/ipn/{KCB_CALLBACK_TOKEN}.
    'enabled' => (bool) env('KCB_IPN_ENABLED', false),
    // A long random secret (32+ characters) in the URL given to KCB, its own and not one of the M-Pesa ones.
    'callback_token' => env('KCB_CALLBACK_TOKEN'),
    // KCB's public key, which proves a notification is KCB's (its Signature header: SHA256withRSA over the body).
    // The PEM text on one line with \n between lines, the base64 inside it, or the full path of a .pem file.
    // Nothing is accepted without it.
    'public_key' => env('KCB_PUBLIC_KEY'),
    // The till or account numbers that are Belbur's, comma separated. KCB signs every client's notifications with the
    // same key, so one for another account is genuine and still not Belbur's money: it waits for an administrator.
    'accounts' => array_values(array_filter(array_map('trim', explode(',', (string) env('KCB_ACCOUNTS', (string) env('BILLING_MPESA_ACCOUNT', '')))))),
    // Optional: only accept notifications from these addresses (ask KCB; it publishes no list).
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('KCB_ALLOWED_IPS', ''))))),
];

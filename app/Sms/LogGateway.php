<?php

namespace App\Sms;

use Illuminate\Support\Facades\Log;

/** Used until an SMS provider is configured: records the message instead of sending it. */
final class LogGateway implements SmsGateway
{
    public function send(string $phone, string $message): array
    {
        Log::info('SMS not sent (no provider configured).', ['to' => $phone, 'message' => $message]);

        return ['status' => 'LOGGED'];
    }

    public function balance(): ?string
    {
        return null;
    }
}

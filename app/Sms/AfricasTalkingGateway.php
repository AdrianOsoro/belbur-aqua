<?php

namespace App\Sms;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Africa's Talking bulk SMS API (https://developers.africastalking.com/docs/sms/sending). */
final class AfricasTalkingGateway implements SmsGateway
{
    public function __construct(
        private string $username,
        private string $apiKey,
        private ?string $from,
        private bool $sandbox,
    ) {}

    public function send(string $phone, string $message): array
    {
        $url = $this->sandbox
            ? 'https://api.sandbox.africastalking.com/version1/messaging'
            : 'https://api.africastalking.com/version1/messaging';
        try {
            $response = Http::asForm()->acceptJson()->timeout(20)
                ->withHeaders(['apiKey' => $this->apiKey])
                ->post($url, array_filter(['username' => $this->username, 'to' => $phone, 'message' => $message, 'from' => $this->from]));
        } catch (Throwable $exception) {
            return ['status' => 'FAILED', 'error' => 'Could not reach Africa\'s Talking: '.$exception->getMessage()];
        }
        $recipient = $response->json('SMSMessageData.Recipients.0');
        if (! $response->successful() || ! is_array($recipient)) {
            return ['status' => 'FAILED', 'error' => 'Africa\'s Talking replied '.$response->status().': '.mb_substr((string) ($response->json('SMSMessageData.Message') ?? $response->body()), 0, 300)];
        }
        if (($recipient['status'] ?? null) !== 'Success') {
            return ['status' => 'FAILED', 'error' => (string) ($recipient['status'] ?? 'Rejected'), 'provider_message_id' => $recipient['messageId'] ?? null];
        }

        return ['status' => 'SENT', 'provider_message_id' => $recipient['messageId'] ?? null];
    }

    /** Account credit from the user data API, e.g. "KES 1234.5000" → "1234.50". */
    public function balance(): ?string
    {
        $url = $this->sandbox ? 'https://api.sandbox.africastalking.com/version1/user' : 'https://api.africastalking.com/version1/user';
        try {
            $response = Http::acceptJson()->timeout(10)->withHeaders(['apiKey' => $this->apiKey])->get($url, ['username' => $this->username]);
        } catch (Throwable) {
            return null;
        }
        $balance = (string) $response->json('UserData.balance', '');
        if (! $response->successful() || preg_match('/(-?\d+(?:\.\d+)?)/', $balance, $match) !== 1) {
            return null;
        }

        return number_format((float) $match[1], 2, '.', '');
    }
}

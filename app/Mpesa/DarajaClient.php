<?php

namespace App\Mpesa;

use App\Support\BusinessDate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Safaricom Daraja client: an access token, registering the C2B callback URLs, and M-Pesa Express
 * (STK push) prompts and their status query.
 */
final class DarajaClient
{
    public function baseUrl(): string
    {
        return config('mpesa.environment') === 'production' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
    }

    public function token(): string
    {
        $key = config('mpesa.consumer_key');
        $secret = config('mpesa.consumer_secret');
        if (blank($key) || blank($secret)) {
            throw new RuntimeException('Set MPESA_CONSUMER_KEY and MPESA_CONSUMER_SECRET from the Daraja app first.');
        }

        return Cache::remember('mpesa:token:'.config('mpesa.environment'), 3000, function () use ($key, $secret): string {
            $response = Http::withBasicAuth((string) $key, (string) $secret)->timeout(20)
                ->get($this->baseUrl().'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('Daraja refused the credentials ('.$response->status().').');
            }

            return $response->json('access_token');
        });
    }

    /**
     * Tell Safaricom where to send payment notifications for the Paybill.
     *
     * @return array<string, mixed> Safaricom's reply
     */
    public function registerC2bUrls(string $confirmationUrl, string $validationUrl): array
    {
        $response = Http::withToken($this->token())->acceptJson()->timeout(20)
            ->post($this->baseUrl().'/mpesa/c2b/v2/registerurl', [
                'ShortCode' => (string) config('mpesa.shortcode'),
                'ResponseType' => 'Completed', // if validation cannot be reached, still complete the payment
                'ConfirmationURL' => $confirmationUrl,
                'ValidationURL' => $validationUrl,
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('Daraja did not register the URLs ('.$response->status().'): '.$response->body());
        }

        return (array) $response->json();
    }

    /**
     * M-Pesa Express: send an "enter your M-Pesa PIN" prompt to a phone (POST /mpesa/stkpush/v1/processrequest,
     * developer.safaricom.co.ke/apis/MpesaExpressSimulate). Asynchronous: the answer here only says Safaricom took
     * the request (ResponseCode "0" and a CheckoutRequestID); the payment's result comes to the callback URL.
     *
     * @return array<string, mixed> Safaricom's reply
     */
    public function stkPush(string $phone, int $amount, string $accountReference, string $description, string $callbackUrl): array
    {
        $shortcode = (string) config('mpesa.stk.shortcode');
        $timestamp = $this->timestamp();

        return $this->stkPost('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $shortcode,
            'Password' => $this->password($shortcode, $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => 'CustomerPayBillOnline',
            'Amount' => $amount, // whole shillings only
            'PartyA' => $phone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => mb_substr($accountReference, 0, 12), // shown to the customer; Daraja allows 12
            'TransactionDesc' => mb_substr($description, 0, 13),
        ]);
    }

    /**
     * M-Pesa Express Query: where a prompt stands (POST /mpesa/stkpushquery/v1/query,
     * developer.safaricom.co.ke/apis/MpesaExpressQuery). ResultCode "0" means paid; it carries no receipt number.
     * A prompt still in progress is answered with an error (errorCode 500.001.1001, "being processed").
     *
     * @return array<string, mixed> Safaricom's reply, error replies included
     */
    public function stkQuery(string $checkoutRequestId): array
    {
        $shortcode = (string) config('mpesa.stk.shortcode');
        $timestamp = $this->timestamp();

        return $this->stkPost('/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $shortcode,
            'Password' => $this->password($shortcode, $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ], errorsToo: true);
    }

    /** Daraja's request password: base64(Shortcode + Passkey + Timestamp). */
    public function password(string $shortcode, string $timestamp): string
    {
        return base64_encode($shortcode.config('mpesa.stk.passkey').$timestamp);
    }

    /** YYYYMMDDHHmmss in Kenyan time, as M-Pesa reads it. */
    private function timestamp(): string
    {
        return now()->setTimezone(BusinessDate::timezone())->format('YmdHis');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function stkPost(string $path, array $body, bool $errorsToo = false): array
    {
        $token = $this->token(); // first: a failure here certainly sent nothing
        try {
            // A short connect timeout tells "never reached Safaricom" apart from "reached it, but no answer came back".
            $response = Http::withToken($token)->acceptJson()->connectTimeout(10)->timeout(30)->post($this->baseUrl().$path, $body);
        } catch (ConnectionException $exception) {
            if (preg_match('/cURL error (6|7):|cURL error 28: (Connection|Resolving) timed out|cURL error 28: Failed to connect/', $exception->getMessage()) === 1) {
                throw new RuntimeException('Could not reach M-Pesa: '.mb_substr($exception->getMessage(), 0, 200), previous: $exception);
            }
            throw new NoAnswerFromMpesa('No answer from M-Pesa: '.mb_substr($exception->getMessage(), 0, 200), previous: $exception);
        }
        if (in_array($response->status(), [502, 504], true)) {
            // A gateway timeout: the request may have been passed on before the gateway gave up.
            throw new NoAnswerFromMpesa('No answer from M-Pesa (HTTP '.$response->status().').');
        }
        $json = $response->json();
        if (! is_array($json) || (! $response->successful() && ! $errorsToo)) {
            // Daraja's error replies name the fault in errorMessage ("Bad Request - Invalid PhoneNumber").
            throw new RuntimeException('M-Pesa refused the request ('.$response->status().'): '.(is_array($json) ? (string) ($json['errorMessage'] ?? $json['ResponseDescription'] ?? '') : mb_substr($response->body(), 0, 200)));
        }

        return $json;
    }
}

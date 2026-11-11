<?php

namespace App\Mpesa;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Minimal Safaricom Daraja client: an access token, and registering the C2B callback URLs. */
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
}

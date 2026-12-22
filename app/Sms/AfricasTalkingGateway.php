<?php

namespace App\Sms;

use App\Http\Controllers\SmsDeliveryReportController;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Africa's Talking bulk SMS API (https://developers.africastalking.com/docs/sms/sending). */
final class AfricasTalkingGateway implements SmsGateway
{
    /** Per-recipient statuses for a temporary fault on Africa's Talking's side: nothing was sent, try again. */
    private const TEMPORARY = ['InternalServerError', 'GatewayError'];

    public function __construct(
        private string $username,
        private string $apiKey,
        private ?string $from,
        private bool $sandbox,
    ) {}

    public function send(string $phone, string $message): array
    {
        $url = $this->url('messaging');
        try {
            // A short connect timeout tells "never reached them" (safe to retry) apart from
            // "reached them but the answer never came back" (the text may have gone out).
            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(20)
                ->withHeaders(['apiKey' => $this->apiKey])
                ->post($url, array_filter(['username' => $this->username, 'to' => $phone, 'message' => $message, 'from' => $this->from]));
        } catch (ConnectionException $exception) {
            return self::neverConnected($exception)
                ? ['status' => 'RETRY', 'error' => 'Could not reach Africa\'s Talking: '.self::short($exception->getMessage())]
                : self::unconfirmed($exception->getMessage());
        } catch (Throwable $exception) {
            return self::unconfirmed($exception->getMessage());
        }

        $status = $response->status();
        if ($status === 429 || $status === 503) {
            return ['status' => 'RETRY', 'error' => 'Africa\'s Talking was busy (HTTP '.$status.').'];
        }
        if ($response->serverError()) {
            // A 500/502/504 can come after the request was processed; do not risk texting twice.
            return self::unconfirmed('Africa\'s Talking replied HTTP '.$status);
        }

        $recipient = $response->json('SMSMessageData.Recipients.0');
        if (! $response->successful() || ! is_array($recipient)) {
            // The whole request refused (no recipient in the answer), e.g. "InvalidSenderId": in plain words when known,
            // with the code kept for checks that look for it, as for one recipient below.
            $said = self::short((string) ($response->json('SMSMessageData.Message') ?? $response->body()));
            $explained = SmsDeliveryReportController::explain($said);

            return ['status' => 'FAILED', 'error' => $explained === $said ? 'Africa\'s Talking replied '.$status.': '.$said : ucfirst($explained).' ('.$said.')'];
        }
        $recipientStatus = (string) ($recipient['status'] ?? 'Rejected');
        // Status codes 100 (Processed), 101 (Sent) and 102 (Queued) all mean accepted: marking "Processed" or
        // "Queued" as failed invited a "Try again" that would text the customer twice.
        if ($recipientStatus === 'Success' || in_array((int) ($recipient['statusCode'] ?? 0), [100, 101, 102], true)) {
            return ['status' => 'SENT', 'provider_message_id' => $recipient['messageId'] ?? null];
        }
        if (in_array($recipientStatus, self::TEMPORARY, true)) {
            return ['status' => 'RETRY', 'error' => 'Africa\'s Talking had a temporary fault ('.$recipientStatus.').'];
        }

        // In plain words, with the code kept for checks that look for it (a number refused for good).
        $explained = SmsDeliveryReportController::explain($recipientStatus);

        return ['status' => 'FAILED', 'error' => $explained === $recipientStatus ? $recipientStatus : ucfirst($explained).' ('.$recipientStatus.')', 'provider_message_id' => $recipient['messageId'] ?? null];
    }

    /** Account credit from the user data API, e.g. "KES 1234.5000" → "1234.50". */
    public function balance(): ?string
    {
        return $this->account()['balance'] ?? null;
    }

    /**
     * Reads the account (the user data API) without sending anything: proves the username and API key work.
     * On failure, says why in words, telling a refused key apart from not reaching Africa's Talking at all.
     *
     * @return array{ok: true, balance: string, currency: string}|array{ok: false, error: string}
     */
    public function account(): array
    {
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(10)->withHeaders(['apiKey' => $this->apiKey])->get($this->url('user'), ['username' => $this->username]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => 'Could not reach Africa\'s Talking: '.self::short($exception->getMessage())];
        }
        $status = $response->status();
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'error' => 'Africa\'s Talking refused the username and API key (HTTP '.$status.'): '.self::short($response->body())];
        }
        $balance = (string) $response->json('UserData.balance', '');
        if (! $response->successful() || preg_match('/([A-Z]{3})?\s*(-?\d+(?:\.\d+)?)/', $balance, $match) !== 1) {
            return ['ok' => false, 'error' => 'Africa\'s Talking replied HTTP '.$status.': '.self::short($response->body())];
        }

        return ['ok' => true, 'balance' => number_format((float) $match[2], 2, '.', ''), 'currency' => $match[1] !== '' ? $match[1] : 'KES'];
    }

    /** Where the calls go: the sandbox or the live API. */
    public function host(): string
    {
        return $this->sandbox ? 'api.sandbox.africastalking.com' : 'api.africastalking.com';
    }

    public function sandbox(): bool
    {
        return $this->sandbox;
    }

    private function url(string $path): string
    {
        return 'https://'.$this->host().'/version1/'.$path;
    }

    /**
     * Whether the request certainly never reached Africa's Talking: the name did not resolve, the
     * connection was refused, or connecting timed out. Any other failure happened after the request
     * may have been received.
     */
    private static function neverConnected(ConnectionException $exception): bool
    {
        return preg_match('/cURL error (6|7):|cURL error 28: (Connection|Resolving) timed out|cURL error 28: Failed to connect/', $exception->getMessage()) === 1;
    }

    /** @return array{status: 'UNCONFIRMED', error: string} */
    private static function unconfirmed(string $detail): array
    {
        return ['status' => 'UNCONFIRMED', 'error' => 'No clear answer from Africa\'s Talking, so this text may have reached the customer ('.self::short($detail).'). Check the Africa\'s Talking dashboard before sending it again.'];
    }

    private static function short(string $text): string
    {
        return mb_substr(trim($text), 0, 200);
    }
}

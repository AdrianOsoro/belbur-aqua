<?php

namespace App\Kcb;

use App\Services\PaymentService;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One payment as KCB's Buni gateway reports it, in either of its two shapes: "account" (flat: transactionReference,
 * transactionAmount, customerReference…) and "till" (nested: requestPayload.additionalData.notificationData).
 *
 * KCB names a payment by its own reference ("FT26305ABC"); the customer's message and KCB's statement name it by its
 * M-Pesa code. The code is taken from the notification when it is there, so the payment is known by one name everywhere.
 */
final readonly class KcbNotification
{
    /**
     * @param  list<string>  $paidTo  every till or account number it names as paid
     * @param  array<string, mixed>  $raw
     */
    private function __construct(
        public string $bankReference,
        public ?string $mpesaCode,
        public string $amount,
        public ?CarbonImmutable $paidAt,
        public ?string $account,
        public ?string $payer,
        public array $paidTo,
        public array $raw,
    ) {}

    /**
     * @param  array<mixed>  $payload
     *
     * @throws ValidationException when it is not a payment this app can take
     */
    public static function read(array $payload): self
    {
        $till = is_array($payload['requestPayload'] ?? null);
        $request = $till ? $payload['requestPayload'] : [];
        $primary = is_array($request['primaryData'] ?? null) ? $request['primaryData'] : [];
        $data = $till ? (is_array($request['additionalData']['notificationData'] ?? null) ? $request['additionalData']['notificationData'] : []) : $payload;

        $reference = strtoupper(self::text($data[$till ? 'transactionID' : 'transactionReference'] ?? null));
        $amount = Decimal::fromMoneyInput(self::text($data[$till ? 'transactionAmt' : 'transactionAmount'] ?? null));
        $currency = strtoupper(self::text($data['currency'] ?? null));
        $errors = array_filter([
            'reference' => preg_match('/\A[A-Z0-9-]{6,20}\z/', $reference) !== 1,
            'amount' => $amount === null || Decimal::compare($amount, '0') <= 0 || Decimal::compare($amount, PaymentService::MAX_AMOUNT) > 0,
            'currency' => ! in_array($currency, ['', 'KES'], true),
        ]);
        if ($errors !== [] || $amount === null) {
            throw ValidationException::withMessages(array_map(fn (): string => 'Not a payment this app can take.', $errors));
        }

        $narration = self::text($data['narration'] ?? null);
        $paidTo = array_filter([self::text($data['tillNumber'] ?? null), self::text($data['creditAccountIdentifier'] ?? null), self::text($data['businessKey'] ?? null), self::text($primary['businessKey'] ?? null)], fn (string $v): bool => $v !== '');
        // What the customer typed: its own field, or after a "#" in the till ("8104670#10427") or the narration.
        $account = self::text($data['customerReference'] ?? null);
        if ($account === '') {
            foreach ([...$paidTo, $narration] as $text) {
                if (preg_match('/#\s*([A-Za-z0-9-]{3,20})/', $text, $match) === 1) {
                    $account = $match[1];
                    break;
                }
            }
        }
        $name = $till ? implode(' ', array_filter(array_map(fn (string $part): string => self::text($data[$part] ?? null), ['firstName', 'middleName', 'lastName']))) : self::text($data['customerName'] ?? null);
        $phone = self::text($data[$till ? 'debitMSISDN' : 'customerMobileNumber'] ?? null);
        $payer = trim($name.($phone !== '' ? ' ('.$phone.')' : ''));

        $paidAt = self::time(self::text($data[$till ? 'transactionDate' : 'timestamp'] ?? null)) ?? ($till ? self::time(self::text($payload['header']['timeStamp'] ?? null)) : null);

        return new self(
            bankReference: $reference,
            // (Not from what the customer typed, there or repeated in the narration: "HOUSENO12A" looks like a code, and
            // every month's payment would then carry the same one.)
            mpesaCode: self::mpesaCode($reference, $paidAt) ?? self::mpesaCode($account === '' ? $narration : str_ireplace($account, ' ', $narration), $paidAt),
            amount: $amount,
            paidAt: $paidAt,
            account: $account !== '' ? mb_substr($account, 0, 100) : null,
            payer: $payer !== '' ? mb_substr($payer, 0, 150) : null,
            paidTo: array_values(array_unique(array_map(fn (string $value): string => trim(explode('#', $value)[0]), $paidTo))),
            // Not the account's balance: it is nobody's business here, and is never used.
            raw: array_diff_key($data, ['balance' => true]),
        );
    }

    /** Whether it was paid to one of Belbur's own tills or accounts (KCB_ACCOUNTS). */
    public function isOurs(): bool
    {
        return array_intersect($this->paidTo, (array) config('kcb.accounts', [])) !== [];
    }

    /**
     * The answer KCB expects, in the shape of what it sent. "0" is taken; anything else is not.
     *
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public static function answer(array $payload, string $id, string $code = '0', string $message = 'Notification received'): array
    {
        if (! is_array($payload['requestPayload'] ?? null)) {
            return ['transactionID' => $id, 'statusCode' => $code, 'statusMessage' => $message];
        }
        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];

        return [
            'header' => ['messageID' => self::text($header['messageID'] ?? null), 'originatorConversationID' => self::text($header['originatorConversationID'] ?? null), 'statusCode' => $code, 'statusMessage' => $message],
            'responsePayload' => ['transactionInfo' => ['transactionId' => $id]],
        ];
    }

    /**
     * An M-Pesa code in a text: ten letters and digits whose first two letters give the year and month it was made
     * (S = 2024, T = 2025…; A = January). A word that only looks like one ("PLOTNO44BX", "ACC8104670") does not, nor
     * does KCB's own reference ("FT26305123"). A real code missed here is safe: the payment keeps KCB's reference, and
     * anything it may repeat waits for an administrator (SamePayment).
     */
    private static function mpesaCode(string $text, ?CarbonImmutable $paidAt): ?string
    {
        preg_match_all('/\b(?=[A-Z0-9]*\d)[A-Z][A-L][A-Z0-9]{8}\b/', strtoupper($text), $codes);
        $day = ($paidAt ?? CarbonImmutable::now())->setTimezone(BusinessDate::timezone());
        foreach ($codes[0] as $code) {
            foreach ([$day, $day->subDay(), $day->addDay()] as $made) {
                if (ord($code[0]) - ord('S') + 2024 === $made->year && ord($code[1]) - ord('A') + 1 === $made->month) {
                    return $code;
                }
            }
        }

        return null;
    }

    /** KCB writes times several ways ("20261105103000", "202611051030", "Thu Nov 05 10:30:00 EAT 2026"). Null when unreadable. */
    private static function time(string $text): ?CarbonImmutable
    {
        foreach (['YmdHis', 'YmdHi', 'Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i:sP', 'D M d H:i:s T Y'] as $format) {
            try {
                $time = CarbonImmutable::createFromFormat('!'.$format, $text, BusinessDate::timezone());
            } catch (Throwable) {
                continue;
            }
            // A real time only: month 13 would roll over into another date. Nor one still to come, or years ago.
            if ($time !== null && $time->format($format) === $text) {
                return $time->isAfter(now()->addMinutes(5)) || $time->isBefore(now()->subYear()) ? null : $time->min(now());
            }
        }

        return null;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) && ! is_bool($value) ? mb_substr(trim((string) $value), 0, 500) : '';
    }
}

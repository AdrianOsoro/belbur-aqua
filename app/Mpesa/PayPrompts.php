<?php

namespace App\Mpesa;

use App\Models\Customer;
use App\Models\MpesaPrompt;
use App\Models\User;
use App\Services\AccountService;
use App\Sms\PhoneNumber;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * "Enter your M-Pesa PIN" prompts (Daraja M-Pesa Express, also called STK push or Lipa na M-Pesa Online).
 *
 * A prompt goes only to the customer's phone on file, for whole shillings, with their customer number as the
 * account (so even Safaricom's C2B notification or the statement would match it). When the customer pays,
 * the money is filed and recorded by MpesaPayments exactly like any M-Pesa payment, keyed on the M-Pesa receipt:
 * the same receipt arriving again by notification or statement is never recorded twice.
 *
 * send() takes a customer and an amount, so a customer-facing "Pay now" can use it later; today only staff do.
 */
final class PayPrompts
{
    /** M-Pesa's own limit for one payment (KES 250,000 since 2023). */
    public const MPESA_MAX = 250000;

    /** Daraja refuses the same amount to the same phone within 2 minutes (result 17, "Rule limited"). */
    private const SECONDS_BETWEEN = 120;

    /** Result codes (developer.safaricom.co.ke/apis/MpesaExpressSimulate, "Result codes"). */
    private const CANCELLED_CODES = ['1032'];

    private const NO_ANSWER_CODES = ['1037', '1019'];

    /** Shown to staff on a prompt Safaricom gave no answer to when it was sent. */
    public const UNANSWERED_SEND = 'M-Pesa gave no answer when this was sent, so the customer may still get this prompt on their phone. Check with them before sending another.';

    public function __construct(private DarajaClient $daraja, private MpesaPayments $payments, private AccountService $accounts) {}

    /** Switched on and every setting present. Without them nothing about prompts is shown. */
    public static function available(): bool
    {
        return (bool) config('mpesa.stk.enabled')
            && filled(config('mpesa.consumer_key')) && filled(config('mpesa.consumer_secret'))
            && filled(config('mpesa.stk.passkey')) && preg_match('/\A\d{5,7}\z/', (string) config('mpesa.stk.shortcode')) === 1
            && strlen((string) config('mpesa.stk.callback_token')) >= 32;
    }

    public function callbackUrl(): string
    {
        return filled(config('mpesa.stk.callback_url')) ? (string) config('mpesa.stk.callback_url')
            : route('mpesa.stk.callback', ['token' => (string) config('mpesa.stk.callback_token')]);
    }

    /** The customer's phone on file as Daraja takes it (2547XXXXXXXX), or null when it is not a Kenyan mobile. */
    public function phoneFor(Customer $customer): ?string
    {
        $phone = PhoneNumber::kenyan($customer->phone);

        return $phone === null ? null : substr($phone, 1);
    }

    /**
     * What to ask for by default: the balance in whole shillings, rounded up (M-Pesa takes no cents), so paying it
     * clears the account; null when nothing is owed. Owner's choice to confirm: rounded up leaves at most 99 cents
     * of credit, where rounded down would leave cents owing and a reminder for them.
     */
    public function balanceAmount(Customer $customer): ?int
    {
        $balance = $this->accounts->accountBalance($customer);
        if (Decimal::compare($balance, '0') <= 0) {
            return null;
        }
        [$whole, $cents] = array_pad(explode('.', Decimal::normalize($balance)), 2, '00');

        return (int) $whole + ((int) $cents > 0 ? 1 : 0);
    }

    /** Why no prompt can be sent to this customer now (in words for staff), or null when one can. */
    public function refusal(Customer $customer): ?string
    {
        if (! self::available()) {
            return 'M-Pesa prompts are not switched on.';
        }
        if ($customer->status !== 'ACTIVE') {
            return 'This account is closed, so a payment to it would not be matched.';
        }
        if ($this->phoneFor($customer) === null) {
            return 'The phone number on file is not a Kenyan mobile number, so no prompt can be sent.';
        }
        $waiting = MpesaPrompt::query()->where('customer_id', $customer->id)->where('status', MpesaPrompt::PENDING)->first();
        if ($waiting !== null) {
            return 'A prompt sent at '.$waiting->created_at->setTimezone(BusinessDate::timezone())->format('H:i').' is still waiting for the customer.';
        }
        $limit = max(1, (int) config('mpesa.stk.per_customer_per_day', 3));
        if ($this->sentToday($customer) >= $limit) {
            return $limit.' '.($limit === 1 ? 'prompt has' : 'prompts have').' already been sent to this customer today. Try again tomorrow.';
        }
        $last = MpesaPrompt::query()->where('customer_id', $customer->id)->max('created_at');
        if ($last !== null && CarbonImmutable::parse($last)->greaterThan(now()->subSeconds(self::SECONDS_BETWEEN))) {
            return 'A prompt was sent less than 2 minutes ago. M-Pesa refuses another one so soon: wait a moment.';
        }
        if ($this->balanceAmount($customer) === null) {
            return 'Nothing is owed on this account.';
        }

        return null;
    }

    /**
     * Send a prompt for a whole-shilling amount to the customer's phone on file. Refused (ValidationException on
     * "amount" or "prompt") when the limits above say no, or when the amount is not a whole number of shillings
     * from 1 up to the balance (rounded up). Owner's choice to confirm: staff may ask for less than the balance,
     * never more.
     *
     * @param  User|null  $by  the member of staff sending it; null for a future customer-initiated "Pay now"
     */
    public function send(Customer $customer, string $amount, ?User $by): MpesaPrompt
    {
        $whole = Decimal::fromMoneyInput($amount);
        if ($whole === null || preg_match('/\A\d+\.00\z/', $whole) !== 1 || (int) $whole < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter a whole number of shillings, e.g. 1500: M-Pesa prompts take no cents.']);
        }
        $shillings = (int) $whole;

        $prompt = DB::transaction(function () use ($customer, $shillings, $by): MpesaPrompt {
            $by = $by === null ? null : Staff::admin($by);
            // The customer row locked: two sends at once see each other's prompt in the daily count.
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            if (($why = $this->refusal($customer)) !== null) {
                throw ValidationException::withMessages(['prompt' => $why]);
            }
            $most = min((int) $this->balanceAmount($customer), self::MPESA_MAX);
            if ($shillings > $most) {
                throw ValidationException::withMessages(['amount' => 'At most KES '.number_format($most).(
                    $most === self::MPESA_MAX ? ', M-Pesa\'s limit for one payment.' : ', the balance owed.')]);
            }
            try {
                $prompt = MpesaPrompt::query()->create([
                    'customer_id' => $customer->id, 'amount' => $shillings.'.00', 'phone' => (string) $this->phoneFor($customer),
                    'account_reference' => mb_substr($customer->customer_number, 0, 12), 'requested_by' => $by?->id, 'status' => MpesaPrompt::PENDING,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['prompt' => 'Another prompt to this customer was sent at the same moment.']);
            }
            ActivityLog::record('mpesa prompt sent', $customer, ['amount' => [null, $shillings.'.00']],
                'M-Pesa prompt for KES '.number_format($shillings).' sent to '.$prompt->phoneForDisplay());

            return $prompt;
        });

        // Outside the transaction: the slot is held by the PENDING row while Safaricom answers.
        try {
            $reply = $this->daraja->stkPush($prompt->phone, $shillings, $prompt->account_reference, 'Water bill', $this->callbackUrl());
        } catch (NoAnswerFromMpesa $exception) {
            // Safaricom may have taken it, with no CheckoutRequestID to ask about it by: the phone may still show the
            // prompt. It counts toward the day's limit (sentToday) and staff are warned, so the customer is not asked to
            // pay twice. If they pay, the payment arrives by notification or statement under the customer number.
            Log::warning('M-Pesa prompt sent, no answer.', ['prompt' => $prompt->id, 'error' => $exception->getMessage()]);
            $prompt->update(['status' => MpesaPrompt::FAILED, 'unanswered_send' => true, 'result_desc' => self::UNANSWERED_SEND, 'resolved_at' => BusinessDate::instant(now())]);

            return $prompt;
        } catch (Throwable $exception) {
            Log::warning('M-Pesa prompt not sent.', ['prompt' => $prompt->id, 'error' => $exception->getMessage()]);
            $prompt->update(['status' => MpesaPrompt::FAILED, 'result_desc' => mb_substr('Not sent: '.$exception->getMessage(), 0, 500), 'resolved_at' => BusinessDate::instant(now())]);

            return $prompt;
        }
        $checkout = $reply['CheckoutRequestID'] ?? null;
        if ((string) ($reply['ResponseCode'] ?? '') !== '0' || ! is_string($checkout) || $checkout === '') {
            $prompt->update(['status' => MpesaPrompt::FAILED, 'result_desc' => mb_substr('Not sent: '.($reply['ResponseDescription'] ?? $reply['errorMessage'] ?? 'M-Pesa did not accept it.'), 0, 500),
                'resolved_at' => BusinessDate::instant(now())]);

            return $prompt;
        }
        $prompt->update(['checkout_request_id' => mb_substr($checkout, 0, 100), 'merchant_request_id' => mb_substr((string) ($reply['MerchantRequestID'] ?? ''), 0, 100) ?: null]);

        return $prompt;
    }

    /**
     * Safaricom's result for a prompt (the callback). Only for a CheckoutRequestID this app was given; each is
     * dealt with once, so Safaricom's retries change nothing. Throws NotFoundHttpException for an unknown request
     * and ValidationException for a malformed result.
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $fromAllowedAddress  the call came from an address on MPESA_STK_ALLOWED_IPS (set and checked)
     */
    public function receive(array $payload, bool $fromAllowedAddress): MpesaPrompt
    {
        $result = $payload['Body']['stkCallback'] ?? null;
        $checkout = is_array($result) ? ($result['CheckoutRequestID'] ?? null) : null;
        if (! is_array($result) || ! is_string($checkout) || $checkout === '' || ! isset($result['ResultCode']) || ! is_scalar($result['ResultCode'])) {
            throw ValidationException::withMessages(['payload' => 'Not an M-Pesa prompt result.']);
        }
        $prompt = MpesaPrompt::query()->where('checkout_request_id', $checkout)->first();
        if ($prompt === null) {
            throw new NotFoundHttpException('No prompt was sent with this CheckoutRequestID.');
        }
        $code = (string) $result['ResultCode'];
        if (self::alreadyAnswered($prompt, $code)) {
            return $prompt; // a retry
        }
        $paid = $code === '0' ? $this->paidDetails($result) : null;
        // Callbacks are not signed. Only a result from Safaricom's addresses (MPESA_STK_ALLOWED_IPS) is recorded with
        // nobody checking. Without the list, Safaricom's status query can confirm that the prompt was paid, but not the
        // receipt number, which comes from the callback alone: whoever held the URL could make one up, and the real
        // receipt arriving later on the statement would be recorded as a second payment. So the payment waits on the
        // M-Pesa page with the query's answer, for an administrator to record (team lead's review of #77).
        // Asked before the lock, so a slow answer holds nothing.
        $hold = null;
        $note = null;
        if ($paid !== null && ! $fromAllowedAddress) {
            $queried = $this->queryResult($checkout, $queryDescription);
            if ($queried === '0') {
                $note = 'Paid from an M-Pesa prompt. Safaricom\'s status check says it was paid. Results are not limited to Safaricom\'s addresses, so check the receipt number on the statement or with the customer, then record it.';
            } elseif ($queried !== null) {
                $hold = 'From an M-Pesa prompt, but Safaricom\'s status check says it was not paid ('.($queryDescription ?: 'code '.$queried).'). Check the receipt with M-Pesa before recording it.';
            } else {
                $note = 'Paid from an M-Pesa prompt. Safaricom\'s status check gave no answer. Results are not limited to Safaricom\'s addresses, so check the receipt number on the statement or with the customer, then record it.';
            }
        }

        return DB::transaction(function () use ($prompt, $code, $result, $paid, $fromAllowedAddress, $hold, $note): MpesaPrompt {
            $prompt = MpesaPrompt::query()->lockForUpdate()->findOrFail($prompt->id);
            if (self::alreadyAnswered($prompt, $code)) {
                return $prompt; // the same retry at the same moment
            }
            if ($paid === null) {
                // A late "not paid" never undoes a payment M-Pesa confirmed (by query or an earlier result).
                if (in_array($prompt->status, [MpesaPrompt::PENDING, MpesaPrompt::TIMED_OUT], true)) {
                    $prompt->fill([
                        'callback_received_at' => BusinessDate::instant(now()),
                        'result_code' => mb_substr($code, 0, 20),
                        'result_desc' => mb_substr((string) ($result['ResultDesc'] ?? ''), 0, 500) ?: null,
                        'status' => self::statusFor($code), 'resolved_at' => BusinessDate::instant(now()),
                    ])->save();
                }

                return $prompt;
            }
            $prompt->fill([
                'callback_received_at' => BusinessDate::instant(now()),
                'result_code' => mb_substr($code, 0, 20),
                'result_desc' => mb_substr((string) ($result['ResultDesc'] ?? ''), 0, 500) ?: null,
            ]);
            $hold = Decimal::compare($paid['amount'], (string) $prompt->amount) !== 0
                ? 'The prompt asked for KES '.Decimal::format((string) $prompt->amount).', but M-Pesa reports KES '.Decimal::format($paid['amount']).' paid. Check the receipt before recording it.'
                : $hold;
            $transaction = $this->payments->receivePromptPayment($paid['receipt'], $paid['amount'], $paid['at'], $prompt->account_reference,
                $paid['phone'] !== null ? '('.$paid['phone'].')' : null, $result, $fromAllowedAddress, $hold, $note);
            $prompt->fill(['status' => MpesaPrompt::PAID, 'mpesa_receipt' => $paid['receipt'], 'mpesa_transaction_id' => $transaction->id, 'resolved_at' => BusinessDate::instant(now())])->save();

            return $prompt;
        });
    }

    /**
     * Ask M-Pesa about one prompt still waiting (the callback may never come). Paid by the query alone, there is no
     * receipt number: the payment is recorded when it arrives by notification or statement, matched by the customer
     * number it was paid to.
     */
    public function check(MpesaPrompt $prompt): MpesaPrompt
    {
        if ($prompt->status !== MpesaPrompt::PENDING || $prompt->checkout_request_id === null) {
            return $prompt;
        }
        $code = $this->queryResult($prompt->checkout_request_id, $description);

        return DB::transaction(function () use ($prompt, $code, $description): MpesaPrompt {
            $prompt = MpesaPrompt::query()->lockForUpdate()->findOrFail($prompt->id);
            if ($prompt->status !== MpesaPrompt::PENDING) {
                return $prompt; // the callback came meanwhile
            }
            $prompt->fill(['last_queried_at' => BusinessDate::instant(now()), 'query_attempts' => $prompt->query_attempts + 1]);
            if ($code !== null) {
                $prompt->fill([
                    'status' => $code === '0' ? MpesaPrompt::PAID : self::statusFor($code), 'result_code' => mb_substr($code, 0, 20),
                    'result_desc' => mb_substr($code === '0'
                        ? 'M-Pesa says it was paid, but its receipt did not reach the app. The payment is recorded when the receipt arrives (Safaricom\'s notification or the statement), under the customer number.'
                        : (string) $description, 0, 500) ?: null,
                    'resolved_at' => BusinessDate::instant(now()),
                ]);
            } elseif ($prompt->created_at->lessThan(now()->subMinutes(max(5, (int) config('mpesa.stk.give_up_after_minutes', 60))))) {
                $prompt->fill(['status' => MpesaPrompt::TIMED_OUT, 'result_desc' => 'No answer from M-Pesa. If the customer did pay, the payment arrives by notification or statement like any other.',
                    'resolved_at' => BusinessDate::instant(now())]);
            }
            $prompt->save();

            return $prompt;
        });
    }

    /** Ask about every prompt still waiting a few minutes after it was sent (scheduled). Returns how many were asked about. */
    public function checkWaiting(): int
    {
        $after = max(1, (int) config('mpesa.stk.query_after_minutes', 3));
        $prompts = MpesaPrompt::query()->where('status', MpesaPrompt::PENDING)->whereNotNull('checkout_request_id')
            ->where('created_at', '<', BusinessDate::instant(now()->subMinutes($after)))
            ->where(fn ($q) => $q->whereNull('last_queried_at')->orWhere('last_queried_at', '<', BusinessDate::instant(now()->subMinutes(2))))
            ->orderBy('id')->limit(50)->get();
        $prompts->each(fn (MpesaPrompt $prompt) => $this->check($prompt));
        // No CheckoutRequestID saved (the server stopped while sending): nothing will ever answer, and none can be asked about.
        MpesaPrompt::query()->where('status', MpesaPrompt::PENDING)->whereNull('checkout_request_id')
            ->where('created_at', '<', BusinessDate::instant(now()->subMinutes(10)))
            // The server may have stopped while Safaricom was taking it, so it is treated as one that got no answer.
            ->update(['status' => MpesaPrompt::FAILED, 'unanswered_send' => true, 'result_desc' => self::UNANSWERED_SEND, 'resolved_at' => BusinessDate::instant(now()), 'updated_at' => BusinessDate::instant(now())]);

        return $prompts->count();
    }

    /**
     * Prompts that reached Safaricom today (Kenyan day), or may have: those it gave no answer to count too. One that
     * Safaricom refused touched no phone, so it does not count.
     */
    public function sentToday(Customer $customer): int
    {
        return MpesaPrompt::query()->where('customer_id', $customer->id)
            ->where('created_at', '>=', BusinessDate::instant(BusinessDate::today()))
            ->where(fn ($q) => $q->whereNotNull('checkout_request_id')->orWhere('status', MpesaPrompt::PENDING)->orWhere('unanswered_send', true))->count();
    }

    /**
     * Whether a result for this prompt was already dealt with, so this one changes nothing (a retry). A paid result
     * is dealt with exactly once (it has its payment). A "not paid" result after any earlier result changes nothing.
     * But a paid result after an earlier "not paid" one is still taken: results are not signed, and a made-up
     * "cancelled" posted first must not shut out Safaricom's real "paid" (a late "not paid" never undoes paid).
     */
    private static function alreadyAnswered(MpesaPrompt $prompt, string $code): bool
    {
        if ($prompt->mpesa_transaction_id !== null) {
            return true;
        }

        return $prompt->callback_received_at !== null && ($code !== '0' || $prompt->result_code === '0');
    }

    private static function statusFor(string $code): string
    {
        return match (true) {
            $code === '0' => MpesaPrompt::PAID,
            in_array($code, self::CANCELLED_CODES, true) => MpesaPrompt::CANCELLED,
            in_array($code, self::NO_ANSWER_CODES, true) => MpesaPrompt::TIMED_OUT,
            default => MpesaPrompt::FAILED,
        };
    }

    /**
     * The STK query's ResultCode, or null while the prompt is still in progress or M-Pesa could not be asked.
     *
     * @param-out string|null $description
     */
    private function queryResult(string $checkout, ?string &$description = null): ?string
    {
        $description = null;
        try {
            $reply = $this->daraja->stkQuery($checkout);
        } catch (Throwable $exception) {
            Log::warning('M-Pesa prompt query failed.', ['checkout' => $checkout, 'error' => $exception->getMessage()]);

            return null;
        }
        if (! isset($reply['ResultCode']) || ! is_scalar($reply['ResultCode']) || (string) ($reply['ResponseCode'] ?? '0') !== '0') {
            return null; // errorCode 500.001.1001: "The transaction is being processed"
        }
        $description = is_scalar($reply['ResultDesc'] ?? null) ? (string) $reply['ResultDesc'] : null;

        return (string) $reply['ResultCode'];
    }

    /**
     * The receipt, amount, time and phone of a paid result, checked as strictly as a C2B notification.
     *
     * @param  array<string, mixed>  $result
     * @return array{receipt: string, amount: string, at: CarbonImmutable, phone: string|null}
     */
    private function paidDetails(array $result): array
    {
        $items = [];
        foreach ((array) ($result['CallbackMetadata']['Item'] ?? []) as $item) {
            if (is_array($item) && isset($item['Name']) && is_string($item['Name']) && array_key_exists('Value', $item) && is_scalar($item['Value'])) {
                $items[$item['Name']] = (string) $item['Value'];
            }
        }
        $receipt = strtoupper(trim($items['MpesaReceiptNumber'] ?? ''));
        // Exact decimal from the JSON text: 1.00 arrives as a float, and json_decode turns 1500.00 into "1500".
        $amount = Decimal::fromMoneyInput($items['Amount'] ?? '');
        $timeText = $items['TransactionDate'] ?? '';
        try {
            $time = CarbonImmutable::createFromFormat('!YmdHis', $timeText, BusinessDate::timezone());
        } catch (Throwable) {
            $time = false;
        }
        if (preg_match('/\A[A-Z0-9]{10}\z/', $receipt) !== 1 || $amount === null || Decimal::compare($amount, '0') <= 0
            || Decimal::compare($amount, (string) self::MPESA_MAX) > 0 || $time === false || $time->format('YmdHis') !== $timeText) {
            throw ValidationException::withMessages(['payload' => 'Not a valid M-Pesa prompt result.']);
        }
        $phone = preg_replace('/[^0-9*]/', '', $items['PhoneNumber'] ?? '');

        return ['receipt' => $receipt, 'amount' => $amount, 'at' => $time, 'phone' => $phone === '' || $phone === null ? null : $phone];
    }
}

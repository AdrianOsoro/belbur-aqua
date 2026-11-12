<?php

namespace App\Sms;

use App\Models\Customer;
use App\Services\AccountService;
use App\Support\ActivityLog;
use App\Support\Decimal;
use App\Support\PaymentInstructions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Answers customers' texts without staff: BAL (or BALANCE) replies with the balance and how to pay;
 * STOP turns off announcements (bills and account notices still go) and START turns them back on.
 * Anything else gets a short help text. One reply per number every ten minutes, so a loop or a
 * prankster cannot run up the SMS bill. Numbers not on any account get no reply.
 */
final class SelfService
{
    public function __construct(private Messenger $messenger, private AccountService $accounts) {}

    public function handle(string $from, string $text): void
    {
        $phone = PhoneNumber::kenyan($from);
        if ($phone === null) {
            return;
        }
        $customers = $this->customers($phone);
        if ($customers->isEmpty()) {
            Log::info('Text from a number on no account.', ['from' => $phone, 'text' => mb_substr($text, 0, 160)]);

            return;
        }
        $keyword = strtoupper(strtok(trim($text), " \n") ?: '');
        // An opt-out is recorded every time, even when the reply below is rate-limited.
        $optOut = match (true) {
            in_array($keyword, self::STOP, true) => true,
            in_array($keyword, self::START, true) => false,
            default => null,
        };
        if ($optOut !== null) {
            $this->setOptOut($customers, $optOut, $phone);
        }
        if (! Cache::add('sms-self-service:'.$phone, true, now()->addMinutes(10))) {
            return;
        }
        $phoneLine = filled(config('billing.business.phone')) ? ' Queries: '.config('billing.business.phone').'.' : '';
        foreach ($customers as $customer) {
            $body = match (true) {
                $optOut === true => 'Belbur Aqua: you will no longer get announcements. Bills, receipts and account notices will still be sent. Text START to get announcements again.',
                $optOut === false => 'Belbur Aqua: you will get our announcements again. Text STOP to stop them.',
                in_array($keyword, ['BAL', 'BALANCE', 'SALIO'], true) => $this->balanceText($customer).$phoneLine,
                default => 'Belbur Aqua: text BAL to get your water balance, or STOP to stop announcements.'.$phoneLine,
            };
            $this->messenger->queue($customer, 'self_service', $body, toPhone: $phone);
        }
    }

    /** Words that stop announcements (English and Swahili), and words that turn them back on. */
    private const STOP = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'ACHA', 'SITISHA'];

    private const START = ['START', 'ANZA'];

    /** @param  Collection<int, Customer>  $customers */
    private function setOptOut(Collection $customers, bool $optOut, string $phone): void
    {
        foreach ($customers as $customer) {
            if ($customer->sms_opt_out === $optOut) {
                continue;
            }
            DB::transaction(function () use ($customer, $optOut, $phone) {
                $customer->update(['sms_opt_out' => $optOut]);
                ActivityLog::record($optOut ? 'announcements stopped' : 'announcements restarted', $customer, ['sms_opt_out' => [! $optOut, $optOut]],
                    ($optOut ? 'Customer texted STOP from ' : 'Customer texted START from ').$phone.($optOut ? ': no more announcements.' : ': announcements on again.'));
            });
        }
    }

    private function balanceText(Customer $customer): string
    {
        $balance = $this->accounts->accountBalance($customer);
        $state = match (Decimal::compare($balance, '0')) {
            1 => 'you owe KES '.Decimal::format($balance).'. Pay via M-Pesa '.PaymentInstructions::text($customer).'.',
            -1 => 'you have KES '.Decimal::format(Decimal::multiply($balance, '-1', 2)).' in credit.',
            default => 'your account is fully paid. Thank you.',
        };

        return 'Belbur Aqua '.$customer->customer_number.': '.$state;
    }

    /** @return Collection<int, Customer> active customers whose phone (or second phone) is this number, at most 3 */
    private function customers(string $phone): Collection
    {
        $last9 = substr(preg_replace('/\D/', '', $phone) ?? '', -9);
        $digits = "RIGHT(REGEXP_REPLACE(COALESCE(%s, ''), '[^0-9]', '', 'g'), 9)";

        return Customer::query()->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereRaw(sprintf($digits, 'phone').' = ?', [$last9])->orWhereRaw(sprintf($digits, 'alt_phone').' = ?', [$last9]))
            ->orderBy('id')->limit(3)->get();
    }
}

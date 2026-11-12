<?php

namespace App\Sms;

use App\Models\Customer;
use App\Services\AccountService;
use App\Support\Decimal;
use App\Support\PaymentInstructions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Answers customers' texts without staff: BAL (or BALANCE) replies with the balance and how to pay.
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
        if (! Cache::add('sms-self-service:'.$phone, true, now()->addMinutes(10))) {
            return;
        }
        $keyword = strtoupper(strtok(trim($text), " \n") ?: '');
        $phoneLine = filled(config('billing.business.phone')) ? ' Queries: '.config('billing.business.phone').'.' : '';
        foreach ($customers as $customer) {
            $body = in_array($keyword, ['BAL', 'BALANCE', 'SALIO'], true)
                ? $this->balanceText($customer).$phoneLine
                : 'Belbur Aqua: text BAL to get your water balance.'.$phoneLine;
            $this->messenger->queue($customer, 'self_service', $body, toPhone: $phone);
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

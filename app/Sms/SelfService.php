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
        // Every account on this number: an opt-out covers them all (a family can share one phone).
        $everyone = $this->customers($phone, limit: null);
        $customers = $everyone->take(3);
        if ($customers->isEmpty()) {
            Log::info('Text from a number on no account.', ['from' => $phone, 'text' => mb_substr($text, 0, 160)]);

            return;
        }
        // The first word, ignoring punctuation and tabs: "Stop.", "STOP!" and "Stop\tplease" all mean STOP.
        $keyword = preg_match('/\p{L}+/u', $text, $word) === 1 ? mb_strtoupper($word[0]) : '';
        // Spelled out with dots or spaces ("S.T.O.P", "s t o p"): the letters of a short text taken together.
        $letters = mb_strtoupper((string) preg_replace('/[^\p{L}]/u', '', $text));
        if (mb_strlen($letters) <= 11 && in_array($letters, [...self::STOP, ...self::START, 'BAL', 'BALANCE', 'SALIO'], true)) {
            $keyword = $letters;
        }
        // An opt-out is recorded every time, even when the reply below is rate-limited.
        $optOut = match (true) {
            in_array($keyword, self::STOP, true) => true,
            in_array($keyword, self::START, true) => false,
            default => null,
        };
        // A repeated STOP (or START) changes nothing and gets no second confirmation text; one that changes
        // something is always confirmed (it was silent if another reply went out in the last ten minutes).
        $changed = $optOut !== null && $this->setOptOut($everyone, $optOut, $phone);
        if ($optOut !== null && ! $changed) {
            return;
        }
        if (! Cache::add('sms-self-service:'.$phone, true, now()->addMinutes(10)) && ! $changed) {
            return;
        }
        // And at most DAILY_REPLIES replies a day per number, whatever it texts: two phones auto-replying to
        // each other with "BAL" could otherwise cost a text every ten minutes all day.
        $isBalance = in_array($keyword, ['BAL', 'BALANCE', 'SALIO'], true);
        // Counted in texts sent: a balance goes once per account on a shared phone.
        $texts = $isBalance ? $customers->count() : 1;
        Cache::add('sms-self-service-day:'.$phone, 0, now()->addDay());
        // (A STOP or START that changed something is always confirmed: the customer must know it took.)
        if (! $changed && (int) Cache::get('sms-self-service-day:'.$phone, 0) + $texts > self::DAILY_REPLIES) {
            return;
        }
        Cache::increment('sms-self-service-day:'.$phone, $texts);
        // The help text at most once a day per number: a phone that auto-replies would otherwise get it every
        // ten minutes, 144 texts a day. BAL, STOP and START are always answered (within the ten minutes).
        if ($optOut === null && ! $isBalance && ! Cache::add('sms-self-service-help:'.$phone, true, now()->addDay())) {
            return;
        }
        $phoneLine = filled(config('billing.business.phone')) ? ' Queries: '.config('billing.business.phone').'.' : '';
        // A balance is per account; a STOP/START confirmation or the help text goes to the phone once.
        foreach ($isBalance ? $customers : $customers->take(1) as $customer) {
            $body = match (true) {
                $optOut === true => 'Belbur Aqua: you will no longer get announcements. Bills, receipts and account notices will still be sent. Text START to get announcements again.',
                $optOut === false => 'Belbur Aqua: you will get our announcements again. Text STOP to stop them.',
                $isBalance => $this->balanceText($customer).$phoneLine,
                default => 'Belbur Aqua: text BAL to get your water balance, or STOP to stop announcements.'.$phoneLine,
            };
            // (A STOP or START confirmation is marked: it is still news after a pause, unlike a balance an hour old.
            // Dropped as out of date, the customer never learnt the opt-out took, and a second STOP got no reply.)
            $this->messenger->queue($customer, 'self_service', $body, $optOut !== null ? 'opt:'.($optOut ? 'stop' : 'start').':'.$phone.':'.now()->format('YmdHisv') : null, toPhone: $phone);
        }
    }

    private const DAILY_REPLIES = 6;

    /** Words that stop announcements (English and Swahili), and words that turn them back on. */
    private const STOP = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'ACHA', 'SITISHA'];

    private const START = ['START', 'ANZA'];

    /**
     * @param  Collection<int, Customer>  $customers
     * @return bool whether any account changed
     */
    private function setOptOut(Collection $customers, bool $optOut, string $phone): bool
    {
        $changed = false;
        foreach ($customers as $customer) {
            if ($customer->sms_opt_out === $optOut) {
                continue;
            }
            $changed = true;
            DB::transaction(function () use ($customer, $optOut, $phone) {
                $customer->update(['sms_opt_out' => $optOut]);
                ActivityLog::record($optOut ? 'announcements stopped' : 'announcements restarted', $customer, ['sms_opt_out' => [! $optOut, $optOut]],
                    ($optOut ? 'Customer texted STOP from ' : 'Customer texted START from ').$phone.($optOut ? ': no more announcements.' : ': announcements on again.'));
            });
        }

        return $changed;
    }

    private function balanceText(Customer $customer): string
    {
        $balance = $this->accounts->accountBalance($customer);
        $state = match (Decimal::compare($balance, '0')) {
            1 => 'you owe KES '.Decimal::format($balance).'. Pay via M-Pesa '.PaymentInstructions::text($customer).'.',
            -1 => 'you have KES '.Decimal::format(Decimal::multiply($balance, '-1', 2)).' in credit.',
            default => 'your account is fully paid. Thank you.',
        };

        // The same opening as every other text ("Belbur Aqua: Mary,"), with the number, since one phone can
        // ask for several accounts.
        return 'Belbur Aqua: '.CustomerNotifications::firstName($customer).' ('.$customer->customer_number.'), '.$state;
    }

    /** @return Collection<int, Customer> active customers whose phone (or second phone) is this number (at most $limit) */
    private function customers(string $phone, ?int $limit = 3): Collection
    {
        $last9 = substr(preg_replace('/\D/', '', $phone) ?? '', -9);
        $digits = "RIGHT(REGEXP_REPLACE(COALESCE(%s, ''), '[^0-9]', '', 'g'), 9)";

        return Customer::query()->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereRaw(sprintf($digits, 'phone').' = ?', [$last9])->orWhereRaw(sprintf($digits, 'alt_phone').' = ?', [$last9]))
            ->orderBy('id')->when($limit !== null, fn ($q) => $q->limit($limit))->get();
    }
}

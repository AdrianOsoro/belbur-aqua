<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\MpesaTransaction;
use App\Mpesa\AccountMatcher;
use App\Services\AccountService;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Unmatched M-Pesa payments and the active customers, for fuzzy-match (belbur-aqua-rust, crates/fuzzy-match), which
 * ranks the customers each payment most likely belongs to and lists customer records that are probably one person.
 *
 * Unlike the other tools' exports this one has names and phone numbers: comparing them is the tool's job. It carries
 * only what the comparison needs and nothing else (no ID numbers, emails, KRA PINs or landlords), and the tool's
 * report names customers and payments by id only.
 *
 * Format 1: {"format": 1,
 *   "customers": [{id, numbers (customer number, earlier customer number, connection numbers, as AccountMatcher::key),
 *                  name, phones (last nine digits), addresses (of its connections), recent_payments (latest 6,
 *                  newest first), open_bills (unpaid on each), owed (or null)}],
 *   "payments": [{id, account (as AccountMatcher::key, or null), payer_name, payer_phone ("712345678", or "7*678"
 *                 when M-Pesa hid the middle), amount}]}
 * Amounts are the stored decimal strings.
 */
final class FuzzyMatchExport
{
    public const FORMAT = 1;

    /** Latest payments sent per customer, for "this customer usually pays this amount". */
    private const RECENT_PAYMENTS = 6;

    public function __construct(private readonly AccountService $accounts) {}

    /** @return array{format: int, customers: list<array<string, mixed>>, payments: list<array<string, mixed>>} */
    public function build(): array
    {
        return ['format' => self::FORMAT, 'customers' => $this->customers(), 'payments' => $this->payments()];
    }

    /** @param  resource  $stream */
    public function write($stream): void
    {
        fwrite($stream, json_encode($this->build(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The payer's phone as its last nine digits, or its first and last digits around one "*" when M-Pesa hid the
     * middle ("MPS 2547****678 ..." gives "7*678"). Null when there is none (Safaricom's newer notifications send a
     * hashed number, which identifies nobody here).
     */
    public static function payerPhone(?string $payer): ?string
    {
        $text = (string) preg_replace('/(?<=[\d*])[\s-]+(?=[\d*])/', '', strtoupper((string) $payer));
        if (preg_match('/(?<![\d*A-Z])(?:254|0)([17][\d*]{7,8})(?![\d*A-Z])/', $text, $match) !== 1) {
            return null;
        }
        $number = $match[1];
        if (! str_contains($number, '*')) {
            return strlen($number) === 9 ? $number : null;
        }
        // Only the digits before the first star and after the last are where they appear to be.
        $start = substr($number, 0, (int) strpos($number, '*'));
        $end = substr($number, (int) strrpos($number, '*') + 1);

        return $start.'*'.$end;
    }

    /** The words of the payer details that can be a name: no receipt codes, numbers or "MPS". */
    public static function payerName(?string $payer): ?string
    {
        $words = array_filter(preg_split('/\s+/', (string) preg_replace('/[^\pL\s]+/u', ' ', (string) preg_replace('/\S*\d\S*/', ' ', strtoupper((string) $payer)))) ?: [],
            fn (string $word) => $word !== '' && $word !== 'MPS');

        return $words === [] ? null : mb_substr(implode(' ', $words), 0, 150);
    }

    /** @return list<array<string, mixed>> */
    private function payments(): array
    {
        $business = AccountMatcher::key((string) config('billing.business.mpesa_account', ''));

        return array_values(MpesaTransaction::query()->where('status', MpesaTransaction::NEEDS_REVIEW)->orderBy('id')
            ->get(['id', 'account_reference', 'payer', 'amount'])
            ->map(function (MpesaTransaction $payment) use ($business): array {
                // "8104670#10427": the bank account, then what the payer typed (as AccountMatcher reads it).
                $reference = (string) $payment->account_reference;
                $account = AccountMatcher::key(str_contains($reference, '#') ? substr($reference, strrpos($reference, '#') + 1) : $reference);

                return [
                    'id' => $payment->id,
                    // Everyone paying through KCB types the bank's account number: it identifies nobody.
                    'account' => $account === '' || $account === $business ? null : $account,
                    'payer_name' => self::payerName($payment->payer),
                    'payer_phone' => self::payerPhone($payment->payer),
                    'amount' => (string) $payment->amount,
                ];
            })->all());
    }

    /** @return list<array<string, mixed>> */
    private function customers(): array
    {
        $customers = DB::table('customers')->where('status', 'ACTIVE')->orderBy('id')
            ->get(['id', 'customer_number', 'previous_customer_number', 'name', 'phone', 'alt_phone']);
        $ids = $customers->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return [];
        }
        $connections = DB::table('connections')->whereIntegerInRaw('customer_id', $ids)->orderBy('id')
            ->get(['customer_id', 'connection_number', 'address'])->groupBy('customer_id');
        $recent = DB::query()->fromSub(DB::table('payments')->whereNull('reversed_at')->whereIntegerInRaw('customer_id', $ids)
            ->selectRaw('customer_id, amount, ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY paid_at DESC, id DESC) AS n'), 'p')
            ->where('n', '<=', self::RECENT_PAYMENTS)->orderBy('customer_id')->orderBy('n')->get()->groupBy('customer_id');
        $allocated = DB::table('payment_allocations')->whereNotNull('bill_id')->selectRaw('bill_id, SUM(amount) AS amount')->groupBy('bill_id');
        $openBills = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->leftJoinSub($allocated, 'a', 'a.bill_id', '=', 'b.id')
            ->whereIntegerInRaw('c.customer_id', $ids)->where('b.status', '!=', BillStatus::Void->value)
            ->whereRaw('b.total_charges > COALESCE(a.amount, 0)')
            ->orderBy('b.billing_period')->orderBy('b.id')
            ->selectRaw('c.customer_id, b.total_charges - COALESCE(a.amount, 0) AS unpaid')->get()->groupBy('customer_id');
        $owed = $this->accounts->balanceQuery($ids)->pluck('balance', 'customer_id');

        return array_values($customers->map(function (\stdClass $customer) use ($connections, $recent, $openBills, $owed): array {
            $own = $connections->get($customer->id, collect());
            $balance = Decimal::normalize((string) $owed->get($customer->id, '0'));

            return [
                'id' => (int) $customer->id,
                'numbers' => array_values(array_unique(array_filter(array_map(AccountMatcher::key(...),
                    [$customer->customer_number, $customer->previous_customer_number, ...$own->pluck('connection_number')->all()])))),
                'name' => (string) $customer->name,
                'phones' => array_values(array_unique(array_filter(array_map(self::phone(...), [$customer->phone, $customer->alt_phone])))),
                'addresses' => array_values(array_unique(array_filter($own->pluck('address')->map(fn ($address) => trim((string) $address))->all()))),
                'recent_payments' => $recent->get($customer->id, collect())->map(fn (\stdClass $p): string => Decimal::normalize((string) $p->amount))->values()->all(),
                'open_bills' => $openBills->get($customer->id, collect())->map(fn (\stdClass $b): string => Decimal::normalize((string) $b->unpaid))->values()->all(),
                // Only what is owed: a credit is not an amount anyone pays.
                'owed' => Decimal::compare($balance, '0') > 0 ? $balance : null,
            ];
        })->all());
    }

    /** The last nine digits, so 0712 345 678 and +254 712 345 678 compare equal (as SharedPhoneNumber does). */
    private static function phone(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }
}

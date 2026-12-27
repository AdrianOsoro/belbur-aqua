<?php

namespace App\Mpesa;

use App\Models\MpesaTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Paybills customers can pay to: the collection account's (KCB's 522533), and optionally one of Belbur's own
 * beside it (Settings → Business). Each has its own statement, so a payment remembers which one it was paid to:
 * held against the other Paybill's statement it would be reported as money that never arrived.
 */
final class Paybills
{
    public static function main(): string
    {
        return trim((string) config('billing.business.mpesa_paybill', ''));
    }

    /** Belbur's own Paybill, where the customer number is the account; empty when there is none, or it is the main one. */
    public static function own(): string
    {
        $own = trim((string) config('billing.business.mpesa_own_paybill', ''));

        return $own === self::main() ? '' : $own;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_values(array_filter([self::main(), self::own()], fn (string $paybill): bool => $paybill !== ''));
    }

    public static function two(): bool
    {
        return count(self::all()) === 2;
    }

    /** "522533 (collection account)", for choosing between the two. */
    public static function label(string $paybill): string
    {
        return $paybill.match (true) {
            ! self::two() => '',
            $paybill === self::own() => ' (Belbur\'s own)',
            $paybill === self::main() => ' (collection account)',
            default => '',
        };
    }

    /** The Paybill a statement is for: the only one, or the one chosen. Null when none is set. */
    public static function forStatement(?string $chosen): ?string
    {
        if (! self::two()) {
            return self::all()[0] ?? null;
        }
        if (! in_array($chosen, self::all(), true)) {
            throw ValidationException::withMessages(['paybill' => 'Choose which Paybill this statement is for.']);
        }

        return $chosen;
    }

    /** A Paybill number as Safaricom or the settings give it, or null when it is not one. */
    public static function number(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/\A\d{5,7}\z/', $value) === 1 ? $value : null;
    }

    /**
     * With two Paybills, refuse a statement read as one Paybill's when Safaricom itself reported any of its receipts
     * on the other: a wrong choice would mark that money as paid to the wrong account.
     *
     * @param  list<string>  $receipts
     */
    public static function refuseWrongStatement(?string $paybill, array $receipts): void
    {
        if ($paybill === null || ! self::two()) {
            return;
        }
        $elsewhere = MpesaTransaction::query()->whereIn('source', ['C2B', 'STK', 'KCB'])->whereIn('trans_id', $receipts)
            ->whereNotNull('paybill')->where('paybill', '!=', $paybill)->orderBy('trans_id')->first();
        if ($elsewhere !== null) {
            throw ValidationException::withMessages(['paybill' => 'This does not look like the statement of Paybill '.$paybill.': receipt '.$elsewhere->trans_id
                .' on it was paid to Paybill '.$elsewhere->paybill.'. Choose the right Paybill and try again.']);
        }
    }

    /**
     * What was recorded from each Paybill since a date: how many payments, how much, and from how many customers
     * (to see how many have started using the second one). Payments whose Paybill is not known are not counted.
     *
     * @return array<string, array{payments: int, total: string, customers: int}>
     */
    public static function received(\DateTimeInterface $since): array
    {
        $rows = DB::table('mpesa_transactions as t')
            ->join('payments as p', fn ($join) => $join->whereRaw('UPPER(TRIM(p.transaction_reference)) = t.trans_id')
                ->where('p.method', 'MPESA')->whereNull('p.reversed_at'))
            ->where('t.paid_at', '>=', $since)->whereIn('t.paybill', self::all())
            ->groupBy('t.paybill')
            ->selectRaw('t.paybill, COUNT(DISTINCT t.id) AS payments, SUM(p.amount) AS total, COUNT(DISTINCT p.customer_id) AS customers')
            ->get()->keyBy('paybill');
        $received = [];
        foreach (self::all() as $paybill) {
            $row = $rows->get($paybill);
            $received[$paybill] = ['payments' => (int) ($row->payments ?? 0), 'total' => (string) ($row->total ?? '0.00'), 'customers' => (int) ($row->customers ?? 0)];
        }

        return $received;
    }
}

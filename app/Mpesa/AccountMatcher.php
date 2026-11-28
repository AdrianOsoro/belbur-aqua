<?php

namespace App\Mpesa;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * Finds the customer an M-Pesa payment is for from the account number the payer typed. Customers pay
 * with their customer number; a connection number is accepted too. Case, spaces and dashes are ignored
 * ("cus 0042" finds CUS-0042). Built once and reused for every row of a statement.
 */
final class AccountMatcher
{
    /** @var array<string, int|false>|null normalized number => customer id, or false when ambiguous */
    private ?array $index = null;

    public static function key(?string $reference): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $reference));
    }

    /**
     * The part of the payer details that stays the same from one payment to the next: the phone (as shown,
     * masked or not) and the name, without the receipt code, "MPS" or the bank account typed. Null unless both
     * a phone with at least six digits showing and a name are there, so it cannot be one common name alone.
     * "MPS 2547****678 UGC11BX7C2 JANE W MWANGI 8104670" gives "2547****678|JANE W MWANGI".
     */
    public static function payerKey(?string $payer): ?string
    {
        $text = strtoupper(trim((string) $payer));
        if (preg_match('/(?<![\d*])((?:254|0)[17][\d*]{7,8})(?![\d*])/', (string) preg_replace('/(?<=[\d*])[\s-]+(?=[\d*])/', '', $text), $match) !== 1
            || preg_match_all('/\d/', $match[1]) < 6) {
            return null;
        }
        $words = array_filter(preg_split('/\s+/', (string) preg_replace('/[^A-Z\s]+/', ' ', (string) preg_replace('/\S*\d\S*/', ' ', $text))) ?: [],
            fn (string $word) => $word !== '' && $word !== 'MPS');
        $name = implode(' ', $words);
        if (strlen(str_replace(' ', '', $name)) < 3) {
            return null;
        }

        return mb_substr($match[1].'|'.$name, 0, 160);
    }

    public function customerId(?string $reference): ?int
    {
        // "8104670#CUS-0042": the bank account, then the customer's own reference.
        if ($reference !== null && str_contains($reference, '#')) {
            $reference = substr($reference, strrpos($reference, '#') + 1);
        }
        $key = self::key($reference);
        // Everyone paying through KCB types the same bank account number: it identifies nobody.
        if ($key === '' || $key === self::key((string) config('billing.business.mpesa_account', ''))) {
            return null;
        }
        $this->index ??= $this->build();
        $id = $this->index[$key] ?? null;

        return is_int($id) ? $id : null;
    }

    public function customer(?string $reference): ?Customer
    {
        $id = $this->customerId($reference);

        return $id === null ? null : Customer::query()->find($id);
    }

    /** @return array<string, int|false> */
    private function build(): array
    {
        $index = [];
        $add = function (?string $number, int $customerId) use (&$index): void {
            $key = self::key($number);
            if ($key !== '') {
                $index[$key] = isset($index[$key]) && $index[$key] !== $customerId ? false : $customerId;
            }
        };
        foreach (DB::table('customers')->select('id', 'customer_number')->cursor() as $row) {
            $add($row->customer_number, (int) $row->id);
        }
        // The CUS- number a customer had before the five-digit numbers (CustomerNumber): anyone who saved it keeps
        // paying with it. A current number always wins over an old one that happens to look the same.
        foreach (DB::table('customers')->whereNotNull('previous_customer_number')->select('id', 'previous_customer_number')->cursor() as $row) {
            if (! isset($index[self::key($row->previous_customer_number)])) {
                $add($row->previous_customer_number, (int) $row->id);
            }
        }
        foreach (DB::table('connections')->select('customer_id', 'connection_number')->cursor() as $row) {
            $key = self::key($row->connection_number);
            // A customer number always wins over a connection number that happens to look the same.
            if ($key !== '' && ! isset($index[$key])) {
                $add($row->connection_number, (int) $row->customer_id);
            }
        }

        return $index;
    }
}

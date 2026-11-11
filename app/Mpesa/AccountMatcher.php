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

<?php

namespace App\Support;

use App\Models\Customer;
use App\Queries\BillingDocuments;
use Illuminate\Support\Carbon;

/**
 * Everything a printed account statement says, worked out once: the browser printout
 * (resources/views/documents/statement.blade.php) and the PDF (StatementsPdf, Typst) both print these.
 */
final class StatementPrintout
{
    /**
     * @param  iterable<array{date: string, type: string, reference: string|null, connection: string|null, debit: string, credit: string, balance: string}>  $ledger  AccountService::fullLedger
     * @return array{customer_name: string, customer_number: string, phone: string|null, balance: string, balance_word: string, entries: list<array{date: string, entry: string, connection: string|null, reference: string|null, charged: string|null, paid: string|null, balance: string}>}
     */
    public static function of(Customer $customer, iterable $ledger, string $accountBalance): array
    {
        $money = fn (string $amount): string => 'KES '.Decimal::format($amount);
        $entries = [];
        foreach ($ledger as $entry) {
            $entries[] = [
                'date' => Carbon::parse($entry['date'])->format('j M Y'),
                'entry' => BillingDocuments::customerLabel($entry['type']),
                'connection' => $entry['connection'],
                'reference' => BillingDocuments::customerReference($entry['reference'] ?? null),
                'charged' => Decimal::compare($entry['debit'], '0') > 0 ? $money($entry['debit']) : null,
                'paid' => Decimal::compare($entry['credit'], '0') > 0 ? $money($entry['credit']) : null,
                'balance' => Decimal::compare($entry['balance'], '0') < 0 ? $money(ltrim($entry['balance'], '-')).' credit' : $money($entry['balance']),
            ];
        }
        [$balance, $word] = match (Decimal::compare($accountBalance, '0')) {
            1 => [$money($accountBalance), 'owed'],
            -1 => [$money(ltrim($accountBalance, '-')), 'credit'],
            default => ['Settled', ''],
        };

        return [
            'customer_name' => (string) $customer->name,
            'customer_number' => (string) $customer->customer_number,
            'phone' => filled($customer->phone) ? (string) $customer->phone : null,
            'balance' => $balance,
            'balance_word' => $word,
            'entries' => $entries,
        ];
    }
}

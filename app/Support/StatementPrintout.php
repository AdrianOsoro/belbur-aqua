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
     * @param  bool  $forStatementLink  for the customer's own statement link (BillingDocuments::publicLabel/publicReference)
     * @return array{customer_name: string, customer_number: string, phone: string|null, balance: string, balance_word: string, entries: list<array{date: string, entry: string, connection: string|null, reference: string|null, charged: string|null, paid: string|null, balance: string}>}
     */
    public static function of(Customer $customer, iterable $ledger, string $accountBalance, bool $forStatementLink = false): array
    {
        // The customer's own link (anyone it reaches can read it): fixed labels and no staff-typed adjustment reference.
        $label = $forStatementLink ? BillingDocuments::publicLabel(...) : BillingDocuments::customerLabel(...);
        $reference = $forStatementLink ? BillingDocuments::publicReference(...)
            : fn (string $type, ?string $reference): ?string => BillingDocuments::customerReference($reference);
        $money = fn (string $amount): string => 'KES '.Decimal::format($amount);
        $entries = [];
        foreach ($ledger as $entry) {
            $entries[] = [
                'date' => Carbon::parse($entry['date'])->format('j M Y'),
                'entry' => $label($entry['type']),
                'connection' => $entry['connection'],
                'reference' => $reference($entry['type'], $entry['reference'] ?? null),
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

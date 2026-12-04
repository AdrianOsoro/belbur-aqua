<?php

namespace App\Services;

use App\Models\Customer;
use App\Queries\BillingDocuments;
use App\Sms\CustomerNotifications;
use App\Support\BusinessDate;
use App\Support\StatementPrintout;
use App\Support\Typst;
use Carbon\CarbonInterface;

/**
 * Account statements as PDF, made on the server by Typst: one customer's (to send by WhatsApp or email), or every
 * customer billed in a month (optionally one zone), in delivery order, to go out with the bills. The words are
 * StatementPrintout's, the same as the browser printout; resources/typst/statements.typ only lays them out.
 */
final class StatementsPdf
{
    public function __construct(private readonly BillingDocuments $documents, private readonly AccountService $accounts) {}

    public function installed(): bool
    {
        return Typst::installed();
    }

    /**
     * @param  list<int>  $customerIds  in the order they are printed
     * @return array{title: string, as_at: string, statements: list<array<string, mixed>>}
     */
    public function data(array $customerIds, string $title): array
    {
        $customers = Customer::query()->whereKey($customerIds)->get()->keyBy('id');
        $balances = $this->accounts->accountBalances(collect($customerIds));
        $statements = [];
        foreach ($customerIds as $id) {
            $customer = $customers->get($id);
            if ($customer !== null) {
                // The whole ledger, as the printout: a statement that stopped part way looked complete.
                $statements[] = StatementPrintout::of($customer, $this->accounts->fullLedger($customer), (string) $balances->get($id, '0.00'));
            }
        }

        return ['title' => $title, 'as_at' => BusinessDate::today()->format('j M Y'), 'statements' => $statements];
    }

    /** One customer's statement; returns the PDF's path (a temporary file: the caller sends it and deletes it). */
    public function forCustomer(Customer $customer): string
    {
        return Typst::pdf('statements.typ', $this->data([$customer->id], 'Account statement · '.$customer->customer_number));
    }

    /**
     * One customer's statement for their own statement link (StatementLinkController): the first name and the last
     * digits of the phone only, as the page shows them, since anyone the link was forwarded to can open it.
     */
    public function forStatementLink(Customer $customer, ?string $phoneEnding): string
    {
        return Typst::pdf('statements.typ', $this->statementLinkData($customer, $phoneEnding));
    }

    /**
     * What forStatementLink() lays out.
     *
     * @return array{title: string, as_at: string, statements: list<array<string, mixed>>}
     */
    public function statementLinkData(Customer $customer, ?string $phoneEnding): array
    {
        // Fixed labels only, no staff-typed adjustment references (StatementPrintout's $forStatementLink).
        $statement = StatementPrintout::of($customer, $this->accounts->fullLedger($customer), $this->accounts->accountBalance($customer), forStatementLink: true);
        $statement['customer_name'] = CustomerNotifications::firstName($customer);
        $statement['phone'] = $phoneEnding !== null ? 'Phone ending '.$phoneEnding : null;

        return ['title' => 'Account statement · '.$customer->customer_number, 'as_at' => BusinessDate::today()->format('j M Y'), 'statements' => [$statement]];
    }

    /** The statement of every customer billed in $month (optionally one zone), in the order the bills go out. */
    public function forMonth(CarbonInterface $month, ?string $zone = null): string
    {
        return Typst::pdf('statements.typ', $this->data($this->documents->customersForMonth($month, $zone),
            'Account statements · '.$month->format('F Y').($zone !== null ? ' · '.$zone : '')));
    }
}

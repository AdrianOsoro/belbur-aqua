<?php

namespace App\Queries;

use App\Bank\BankReconciliation;
use App\Models\ExpenseCategory;
use App\Models\WasrebFigure;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The reports offered as Excel workbooks (App\Support\ReportXlsx), as report-xlsx's spec: the same rows from the
 * same queries as each report's CSV, with each column's type (money, date, ...) and which are totalled. The
 * columns are the CSV's, in its order, so the two always agree (tests/Feature/ReportXlsxTest.php checks that).
 *
 * Money goes as decimal strings, never floats: report-xlsx stores each amount exactly.
 */
final class ReportWorkbooks
{
    public function __construct(
        private readonly FinancialReports $reports,
        private readonly BillingDocuments $documents,
        private readonly CashUp $cashUp,
    ) {}

    /**
     * Aged debt, as the Finance report's Aged debt tab and its CSV (same search and order).
     *
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function agedDebt(string $search = '', string $sort = 'total'): array
    {
        $columns = [self::text('Customer number'), self::text('Customer'), self::text('Status')];
        foreach (FinancialReports::BANDS as [$label]) {
            $columns[] = self::money($label, total: true);
        }
        $columns[] = self::money('Total owed', total: true);
        $columns[] = ['header' => 'Oldest due', 'type' => 'date'];
        $columns[] = self::money('Account balance', total: true);

        $rows = [];
        foreach ($this->reports->agedDebt($search, $sort)->lazy(500) as $row) {
            $bands = array_map(fn (string $band): string => Decimal::normalize((string) $row->{$band}), array_keys(FinancialReports::BANDS));
            $rows[] = [(string) $row->customer_number, (string) $row->name, (string) $row->status, ...$bands,
                Decimal::normalize((string) $row->total), $row->oldest_due !== null ? substr((string) $row->oldest_due, 0, 10) : null,
                Decimal::normalize((string) $row->balance)];
        }
        $search = trim($search);

        return [
            'title' => 'Aged debt',
            'period' => 'As at '.BusinessDate::today()->format('j F Y'),
            'about' => array_values(array_filter([
                'Unpaid charges by how long they have been overdue: water bills from their due date; fees and adjustments from the day they were charged. Credit a customer holds is taken off their oldest debt first, and shown in their account balance.',
                $search !== '' ? 'Only customers whose name or number contains "'.$search.'".' : null,
                $sort === 'oldest' ? 'Oldest debt first.' : 'Largest debt first.',
            ])),
            'sheets' => [['name' => 'Aged debt', 'columns' => $columns, 'rows' => $rows]],
        ];
    }

    /**
     * Billing and collections by month, as the Finance report's tab and its CSV.
     *
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function billingAndCollections(int $months = 12): array
    {
        $rows = [];
        foreach ($this->reports->billingAndCollections($months, earlier: true) as $row) {
            $rows[] = [$row['month']->format('F Y'), $row['water'], $row['levies'], $row['fees'], $row['adjustments'], $row['billed'], $row['collected'],
                $row['billsPaid'], $row['billsDue'] ? 'Yes' : 'No, so far', $row['partial'] ? 'Yes' : 'No'];
        }
        $first = $rows[0][0] ?? null;
        $end = BusinessDate::today()->format('F Y');

        return [
            'title' => 'Billing and collections',
            'period' => $first !== null && $first !== $end ? $first.' to '.$end.' (to '.BusinessDate::today()->format('j F Y').')' : $end,
            'about' => [
                'Billed: water bills by the month they were issued (a September bill issued in October counts in October), plus reconnection and new-service fees and debit adjustments, less billing corrections (opening balances are not new billing).',
                'Of which levies: the part of the water bills that is levies (a percentage of the water charge set on the tariff). It is already in water bills issued, so it is not added again in total billed.',
                'Collected: payments received in that month, less payments reversed in it.',
                'Water bills paid: of that month\'s water bills, the share paid so far. Bills go out at the end of the month, so most are paid in the next one; the share is "so far" until all of them are past their due date.',
                'The last month is not over yet: its figures will still grow.',
                ...(SheetHistory::reaches(BusinessDate::today()->startOfMonth()->subMonths($months - 1)) ? ['Months before the app: bills and payments from the Google Sheet.'] : []),
            ],
            'sheets' => [['name' => 'Billing and collections', 'columns' => [
                self::text('Month'), self::money('Water bills issued', total: true), self::money('Of which levies', total: true), self::money('Fees', total: true),
                self::money('Adjustments', total: true), self::money('Total billed', total: true), self::money('Collected', total: true),
                ['header' => 'Water bills paid', 'type' => 'percent', 'decimals' => 1], self::text('Bills all past due'), self::text('Month not over'),
            ], 'rows' => $rows]],
        ];
    }

    /**
     * A month's bills (optionally one zone), as the billing run's bills CSV and in its order (delivery order).
     *
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function monthBills(CarbonInterface $period, ?string $zone = null): array
    {
        $rows = [];
        foreach ($this->documents->billsForMonth($period, $zone) as $doc) {
            $bill = $doc['bill'];
            $customer = $bill->connection->customer;
            $rows[] = [
                (string) $bill->bill_number, (string) $customer->customer_number, (string) $customer->name, $customer->phone !== null ? (string) $customer->phone : null,
                (string) $bill->connection->connection_number, $bill->connection->zone, $bill->billing_period->format('F Y'),
                self::decimal($bill->previous_reading), self::decimal($bill->current_reading), self::decimal($bill->consumption),
                $bill->meterReading?->is_estimated ? 'Yes' : 'No',
                (string) $bill->total_charges, $doc['paid'], $doc['outstanding'], $bill->due_date->toDateString(), (string) $bill->status, $doc['accountBalance'],
            ];
        }
        $month = $period->format('F Y');

        return [
            'title' => 'Bills for '.$month.($zone !== null ? ', '.$zone : ''),
            'period' => $month.($zone !== null ? ', zone '.$zone : ', every zone'),
            'about' => [
                'Every bill for '.$month.($zone !== null ? ' in zone '.$zone : '').', in delivery order (by zone, then along the meter agent\'s walk).',
                'Paid is what has been allocated to the bill so far; outstanding is what is still owed on it, after any credit the customer holds.',
                // A customer with two connections has two bills here and the same balance on each: adding them up
                // would count it twice.
                'Account balance is the customer\'s whole balance (a credit is negative). It is not totalled: a customer with more than one connection appears once for each.',
            ],
            'sheets' => [['name' => 'Bills '.$period->format('M Y'), 'columns' => [
                self::text('Bill number'), self::text('Customer number'), self::text('Customer'), self::text('Phone'), self::text('Connection'),
                self::text('Zone'), self::text('Month'), self::quantity('Previous reading'), self::quantity('Current reading'),
                self::quantity('Consumption (m³)', total: true), self::text('Estimated'), self::money('Total charges', total: true),
                self::money('Paid', total: true), self::money('Outstanding', total: true), ['header' => 'Due date', 'type' => 'date'],
                self::text('Status'), self::money('Account balance'),
            ], 'rows' => $rows]],
        ];
    }

    /**
     * A month's accounts journal for the accountant, as the Cash-up tab's CSV. Not totalled: its lines are billing,
     * money in, money banked and corrections, which do not add up to anything.
     *
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function accountsJournal(CarbonInterface $month): array
    {
        $rows = array_map(fn (array $row): array => [$row['date'], $row['kind'], $row['amount']], $this->cashUp->monthJournal($month));

        return [
            'title' => 'Accounts for '.$month->format('F Y'),
            'period' => $month->format('F Y'),
            'about' => [
                'Each day\'s water billed (by the day bills were issued), fees, adjustments, money received and reversed by method, and cash banked, by Nairobi date.',
                'A reversal is booked on the day it was made, so a month already sent to the accountant stays as it was.',
                'Not totalled: billing, money in and money banked do not add up to one figure.',
            ],
            'sheets' => [['name' => 'Accounts '.$month->format('M Y'), 'columns' => [
                ['header' => 'Date', 'type' => 'date'], self::text('Item'), self::money('Amount'),
            ], 'rows' => $rows]],
        ];
    }

    /**
     * A period's bank reconciliation (Financial reports → Bank statement), as its CSV.
     *
     * @param  array<string, mixed>  $report  from App\Bank\BankReconciliation::period()
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function bankReconciliation(array $report): array
    {
        $period = CarbonImmutable::parse($report['from'])->format('j M Y').' to '.CarbonImmutable::parse($report['to'])->format('j M Y');

        return [
            'title' => 'Bank reconciliation, '.$period,
            'period' => $period,
            'about' => [
                'Imported bank statements held against the cash deposits and bank payments recorded in the app, by statement date and recorded date.',
                'Statement amounts: money in positive, money out negative. "Recorded, not on the statement" is worth a look: a deposit missing or short at the bank, or a slip typed wrongly.',
                'Not totalled: the sections overlap (a matched row has both amounts).',
            ],
            'sheets' => [['name' => 'Bank reconciliation', 'columns' => [
                self::text('Section'), ['header' => 'Statement date', 'type' => 'date'], self::text('Account'), self::text('Statement description'), self::text('Statement reference'), self::money('Statement amount'),
                self::text('Recorded'), ['header' => 'Recorded date', 'type' => 'date'], self::text('Recorded reference'), self::money('Recorded amount'), self::text('Note'),
            ], 'rows' => BankReconciliation::rows($report)]],
        ];
    }

    /**
     * The WASREB report's indicator columns, in the CSV's order.
     *
     * @return list<array<string, mixed>>
     */
    public static function wasrebColumns(): array
    {
        return [self::text('Indicator'), self::text('Cluster'), ['header' => 'Value', 'type' => 'quantity', 'decimals' => 1], self::text('Unit'),
            self::text('WASREB band'), self::text('WASREB bands'), self::text('Worked out'), self::text('Data from'), self::text('Notes'), self::text('Missing')];
    }

    /**
     * An indicator as a row of the CSV and of the workbook's Indicators sheet.
     *
     * @param  array{name: string, cluster: string, value: string|null, unit: string, band: string|null, bands: string, formula: string, source: string, notes: list<string>, missing: list<string>}  $indicator
     * @return list<string|null>
     */
    public static function wasrebRow(array $indicator): array
    {
        return [$indicator['name'], $indicator['cluster'], $indicator['value'], $indicator['unit'], $indicator['band'] ?? ($indicator['value'] === null ? 'Not worked out' : 'No band'),
            $indicator['bands'], $indicator['formula'], $indicator['source'], implode(' ', $indicator['notes']) ?: null, implode(' ', $indicator['missing']) ?: null];
    }

    /**
     * The WASREB report pack for a financial year (WasrebReport): the indicators, the months they come from, the
     * figures entered by hand and how each expense category counts, with definitions and sources on the About sheet.
     *
     * @return array{title: string, period: string, about: list<string>, sheets: list<array<string, mixed>>}
     */
    public function wasreb(int $year): array
    {
        $report = app(WasrebReport::class)->forYear($year);
        $months = array_map(fn (array $m): array => [$m['month']->format('F Y'), $m['extracted'], $m['domestic'], $m['billedM3'], $m['waterCounted'] ? 'Yes' : 'No',
            $m['waterBilled'], $m['feesBilled'], $m['billed'], $m['collected'], $m['om'], $m['staff'], $m['notOm']], $report['months']);
        $figures = [];
        foreach (WasrebFigure::FIGURES as $key => $definition) {
            $figure = $report['figures'][$key] ?? null;
            $figures[] = [$definition['label'], $figure !== null ? (string) $figure->value : null, $definition['unit'], $figure?->note,
                $figure?->recorder?->name, $figure?->updated_at?->copy()->setTimezone(BusinessDate::timezone())->toDateString()];
        }
        $classes = ExpenseCategory::WASREB_CLASSES;
        $categories = array_map(fn (array $c): array => [$c['name'], $c['class'] !== null ? $classes[$c['class']] : 'Running cost (O&M)', $c['amount']], $report['categories']);
        $about = [...$report['notes'], 'Water service provider performance indicators as WASREB (the Water Services Regulatory Board) defines them, for the financial year 1 July '.$year.' to 30 June '.($year + 1).'. Bands are WASREB\'s for a small provider (under 5,000 connections): good, poor, and satisfactory for anything in between.'];
        foreach ($report['indicators'] as $indicator) {
            $about[] = $indicator['name'].': '.$indicator['formula'].'. Bands: '.$indicator['bands'].'.';
        }
        $about[] = 'Sources: '.implode('; ', WasrebReport::SOURCES).'.';

        return [
            'title' => 'WASREB report '.$report['label'],
            'period' => 'Financial year '.$report['label'].': '.$report['period'],
            'about' => $about,
            'sheets' => [
                ['name' => 'Indicators', 'columns' => self::wasrebColumns(), 'rows' => array_map(self::wasrebRow(...), $report['indicators'])],
                ['name' => 'Months', 'columns' => [self::text('Month'), self::quantity('Water produced (m³)', total: true), self::quantity('Homestead use (m³)', total: true),
                    self::quantity('Water billed (m³)', total: true), self::text('In the water balance'), self::money('Water bills for the month', total: true),
                    self::money('Fees and adjustments', total: true), self::money('Billed', total: true), self::money('Collected', total: true),
                    self::money('O&M costs', total: true), self::money('Of which staff costs', total: true), self::money('Not O&M', total: true)], 'rows' => $months],
                ['name' => 'Figures entered', 'columns' => [self::text('Figure'), self::quantity('Value'), self::text('Unit'), self::text('Note'), self::text('Recorded by'),
                    ['header' => 'Recorded on', 'type' => 'date']], 'rows' => $figures],
                ['name' => 'Expense categories', 'columns' => [self::text('Category'), self::text('Counts as'), self::money('Spent in these months', total: true)], 'rows' => $categories],
            ],
        ];
    }

    /** @return array{header: string, type: string} */
    private static function text(string $header): array
    {
        return ['header' => $header, 'type' => 'text'];
    }

    /** @return array{header: string, type: string, total: bool} */
    private static function money(string $header, bool $total = false): array
    {
        return ['header' => $header, 'type' => 'money', 'total' => $total];
    }

    /** @return array{header: string, type: string, decimals: int, total: bool} */
    private static function quantity(string $header, bool $total = false): array
    {
        return ['header' => $header, 'type' => 'quantity', 'decimals' => 2, 'total' => $total];
    }

    private static function decimal(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}

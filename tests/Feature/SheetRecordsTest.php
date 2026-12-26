<?php

use App\Imports\Customers\SheetHistoryImport;
use App\Imports\Customers\SheetRecordsImport;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Queries\FinancialReports;
use App\Queries\MoneyFlow;
use App\Queries\SheetHistory;
use App\Services\AccountService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// The Google Sheet's connection fees, texts, disconnections and meter changes: added to look back on, with everything
// already in the app left as it was (client, 26 Dec 2026). Synthetic people, in the live workbook's shape.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-27 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $customer = function (string $number, ?string $id, string $name, string $phone): Customer {
        $customer = Customer::create(['customer_number' => $number, 'legacy_customer_id' => $id, 'name' => $name, 'phone' => $phone, 'status' => 'ACTIVE']);
        Connection::create(['connection_number' => 'C-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE']);

        return $customer;
    };
    $this->alpha = $customer('R-1', '4210000000001', 'Alpha Synthetic', '0700000001');
    $this->bravo = $customer('R-2', '4210000000002', 'Bravo Synthetic', '0700000002');
    $bill = ['CustomerID' => 4210000000001, 'MeterNo' => 'M', 'MonthKey' => '2026-11', 'BillDate' => '2026-12-02', 'Consumption' => 5, 'ConsumptionCharge' => 800, 'Bill' => 1000, 'Arrears' => 250.5, 'TotalDue' => 1251, 'PaidAmount' => 1251];
    $fee = fn (?int $id, string $name, string $phone, int $paid, string $status): array => ['CustomerID' => $id, 'AccountKey' => $name, 'CustomerName' => $name, 'TelNumber' => $phone, 'RequiredFee' => 33000, 'TotalPaid' => $paid, 'Status' => $status];
    $paid = fn (string $name, int $amount, mixed $date, string $notes = ''): array => ['AccountKey' => $name, 'AmountPaid' => $amount, 'PaymentDate' => $date, 'PaymentMethod' => 'KCB', 'Notes' => $notes];
    $this->sheets = [
        'Customers' => [
            ['CustomerID' => 4210000000001, 'DisconnectedDate' => '2026-06-03', 'DisconnectedReason' => 'Non-payment', 'ReconnectedDate' => '2026-10-04', 'DisconnectedBy' => 'Plumber', 'DisconnectedNote' => ''],
            ['CustomerID' => 4210000000002],
        ],
        'Readings_Bills' => [$bill],
        'Payments_Log' => [['CustomerID' => 4210000000001, 'BillMonth' => '2026-11-01', 'AmountPaid' => 1251, 'MpesaRef' => 'SYNAB00001', 'PaymentDate' => '2026-12-10']],
        'Connection_Fees' => [
            $fee(4210000000001, 'Alpha Synthetic', '', 33000, 'Fully Paid'),
            $fee(null, "Bravo Synthetic - Ng'ondu", '', 30000, 'Pending - KES 3,000 owing'),
            $fee(null, 'Nobody Here', '0711111111', 5000, 'Pending'),
            $fee(null, 'ALPHA SYNTHETIC', '', 33000, 'Fully Paid'), // twice
            $fee(null, "Pasted\tline\t-3000", '', 0, ''),
        ],
        'Connection_Fee_Payments_Log' => [
            $paid('Alpha Synthetic', 20000, new DateTimeImmutable('2026-07-01')), $paid('alpha synthetic', 13000, '30/11/0202'),
            $paid("Bravo Synthetic - Ng'ondu", 30000, new DateTimeImmutable('2026-08-02')),
            $paid('Nobody Here', 8000, new DateTimeImmutable('2026-09-01')), $paid('Nobody Here', -3000, new DateTimeImmutable('2026-10-01'), 'Refund'),
        ],
        'SMS_Log' => [
            ['SentAt' => new DateTimeImmutable('2026-12-02 22:11:00'), 'CustomerID' => 4210000000001, 'Phone' => 254700000001, 'Month' => new DateTimeImmutable('2026-11-01'), 'Message' => "Your bill is ready.\nPay by 17 Dec."],
            ['SentAt' => new DateTimeImmutable('2026-11-14 09:07:00'), 'CustomerID' => 4210000000002, 'Phone' => 254700000002, 'Month' => 'Announcement', 'Message' => 'No water on Monday.'],
        ],
        'Reconnections' => [['CustomerID' => 4210000000001, 'ReconnectedDate' => new DateTimeImmutable('2026-10-03'), 'Fee Charged (KES)' => 1000]],
        'Meter_Replacements' => [['CustomerID' => 4210000000002, 'OldMeterNo' => 111, 'OldMeterFinalReading' => 62.3909, 'NewMeterNo' => 222, 'NewMeterStartReading' => 0, 'ReplacementDate' => '2026-08', 'Notes' => 'Swapped']],
    ];
    $history = app(SheetHistoryImport::class);
    $history->save($history->match($history->rows($this->sheets), CarbonImmutable::parse('2026-12-24')));
    DB::table('sheet_bills')->update(['arrears' => null, 'total_due' => null, 'paid_amount' => null]); // as brought over before these were kept
    $this->match = fn (): array => app(SheetRecordsImport::class)->match(app(SheetRecordsImport::class)->rows($this->sheets));
});

it('adds the records and leaves everything already there as it was', function () {
    $accounts = app(AccountService::class);
    $tables = ['customers', 'connections', 'bills', 'payments', 'account_adjustments', 'service_fees', 'connection_status_events', 'sms_messages', 'work_orders', 'sheet_payments'];
    $state = fn (): array => [
        'rows' => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->toArray(), array_combine($tables, $tables)),
        'bills' => DB::table('sheet_bills')->orderBy('id')->get(['id', 'customer_id', 'billing_period', 'total_charges', 'unpaid', 'consumption', 'created_at'])->toArray(),
        'balances' => [$accounts->accountBalance($this->alpha), $accounts->accountBalance($this->bravo)],
        'owed' => app(FinancialReports::class)->agedDebtTotals(),
        'in' => app(MoneyFlow::class)->history(CarbonImmutable::parse('2026-12-01'), 7),
    ];
    $before = $state();

    app(SheetRecordsImport::class)->save(($this->match)());
    app(SheetRecordsImport::class)->save(($this->match)()); // again: not doubled

    expect($state())->toEqual($before)
        ->and(array_map(fn (string $t): int => DB::table($t)->count(), ['sheet_connection_fees', 'sheet_connection_fee_payments', 'sheet_messages', 'sheet_events']))->toBe([3, 5, 2, 3])
        ->and((array) DB::table('sheet_bills')->sole(['arrears', 'total_due', 'paid_amount']))->toBe(['arrears' => '250.50', 'total_due' => '1251.00', 'paid_amount' => '1251.00']);
});

it('matches fee accounts by number, then name, and keeps the rest under their own name', function () {
    $matched = ($this->match)();

    expect(array_column($matched['fees'], 'customer_id', 'name'))->toBe(['Alpha Synthetic' => $this->alpha->id, "Bravo Synthetic - Ng'ondu" => $this->bravo->id, 'Nobody Here' => null])
        ->and($matched['fees'][0]['payments'][1])->toMatchArray(['paid_on' => null, 'amount' => '13000.00', 'notes' => 'Date in the Sheet: 30/11/0202'])
        ->and($matched['problems'])->toBe([])
        ->and(implode(' ', $matched['notes']))->toContain('listed twice')->toContain('pasted')->toContain('Nobody Here: no such customer');
});

it('puts the texts on Nairobi time and says what happened to the water and the meter', function () {
    app(SheetRecordsImport::class)->save(($this->match)());

    expect(SheetHistory::messagesOf($this->alpha->id)->sole()->sent_at)->toBe('2026-12-03 06:11:00')
        ->and(SheetHistory::eventsOf($this->alpha->id)->map(fn ($e) => [$e->kind, $e->happened_on, $e->detail])->all())->toBe([
            ['reconnected', '2026-10-03', 'Reconnection fee KES 1,000.00'], ['disconnected', '2026-06-03', 'Non-payment · by Plumber'],
        ])
        ->and(SheetHistory::eventsOf($this->bravo->id)->sole()->detail)->toBe('Old meter 111, last reading 62.3909 · New meter 222, from 0 · Swapped');
});

it('shows them on the customer and on New connections', function () {
    app(SheetRecordsImport::class)->save(($this->match)());

    Livewire::test('admin.billing.account-bills', ['customerId' => $this->alpha->id])->assertSeeInOrder(['Before the app', 'Arrears', 'Total due', 'Paid', '250.50', '1,251.00']);
    Livewire::test('admin.billing.account-payments', ['customerId' => $this->alpha->id])->assertSeeInOrder(['Connection fee before the app', 'No date', '13,000.00']);
    Livewire::test('admin.billing.customer-messages', ['customerId' => $this->alpha->id])->assertSeeInOrder(['Before the app', '3 Dec 2026 09:11', 'Your bill is ready.']);
    Livewire::test('admin.customers.customer-overview', ['customerId' => $this->alpha->id])->assertSee('Water disconnected')->assertSee('Connection fee paid')->assertSee('Text sent');
    Livewire::test('admin.service-management.new-service-fees')->assertSeeInOrder(['Before the app: 3 connection fees', '68,000.00', 'received'])->assertSee('Nobody Here');
});

it('saves nothing when a saved bill or a customer cannot be found', function () {
    $this->sheets['Readings_Bills'][0]['Bill'] = 999;
    $this->sheets['SMS_Log'][0]['CustomerID'] = 4210000000099;
    $matched = ($this->match)();

    expect($matched['problems'])->toHaveCount(2)->and(fn () => app(SheetRecordsImport::class)->save($matched))->toThrow(RuntimeException::class)
        ->and(DB::table('sheet_messages')->count())->toBe(0);
});

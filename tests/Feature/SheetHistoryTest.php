<?php

use App\Imports\Customers\SheetHistoryImport;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\AdminOverview;
use App\Queries\CustomerTimeline;
use App\Queries\FinancialReports;
use App\Queries\MoneyFlow;
use App\Queries\WaterBalance;
use App\Services\AccountService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

// The Google Sheet's bills and payments from before the app: for charts and looking back, never for a balance
// (client, 26 Dec 2026). Synthetic people, in the live workbook's shape.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-27 10:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'History', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $id, string $meter, string $zone): Customer {
        $customer = Customer::create(['customer_number' => 'H-'.$id, 'legacy_customer_id' => $id, 'name' => 'Synthetic '.$id, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'HC-'.$id, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone, 'connected_at' => '2026-01-01']);
        MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => $meter, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-11-01', 'initial_reading' => '30', 'created_by' => $this->admin->id]);

        return $customer;
    };
    $this->alpha = ($this->customer)('4210000000001', 'H-M-1', 'Belbur');
    $this->bravo = ($this->customer)('4210000000002', 'H-M-2', 'Gichobo');
    $this->bill = fn (int $id, string $meter, string $month, string $billed, float $from, float $to, float $bill, float $arrears, float $due, float $paid): array => compact('id') + [
        'CustomerID' => $id, 'MeterNo' => $meter, 'MonthKey' => $month, 'BillDate' => $billed, 'DueDate' => Carbon::parse($billed)->addDays(15)->toDateString(),
        'PreviousReading' => $from, 'CurrentReading' => $to, 'Consumption' => $to - $from, 'ConsumptionCharge' => $bill - 50, 'Bill' => $bill, 'Arrears' => $arrears, 'TotalDue' => $due, 'PaidAmount' => $paid,
    ];
    $this->sheets = [
        'Customers' => [['CustomerID' => 4210000000001], ['CustomerID' => 4210000000002]],
        'Readings_Bills' => [
            ($this->bill)(4210000000001, 'H-M-1', '2026-10', '2026-11-02', 10, 20, 1000, 0, 1000, 0),
            ($this->bill)(4210000000001, 'H-M-1', '2026-11', '2026-12-02', 20, 30, 1000, 1000, 2000, 700), // 1,300 left: 1,000 of November, 300 of October
            ($this->bill)(4210000000002, 'OLD-NO', '2026-11', '2026-12-02', 5, 9, 400, 0, 400, 400),
            ($this->bill)(4210000000001, 'H-M-1', '2026-12', '2027-01-02', 30, 40, 1000, 0, 1000, 0), // the app's own month
        ],
        'Payments_Log' => [
            ['CustomerID' => 4210000000001, 'BillMonth' => '2026-11-01', 'AmountPaid' => 700, 'MpesaRef' => 'SYNAB00001', 'PaymentDate' => '2026-12-10'],
            ['CustomerID' => 4210000000002, 'BillMonth' => '2026-11-01', 'AmountPaid' => 400, 'MpesaRef' => 'CASH', 'PaymentDate' => '2029-12-05'], // the year is wrong
            ['CustomerID' => 4210000000002, 'BillMonth' => '2026-11-01', 'AmountPaid' => 90, 'MpesaRef' => 'SYNAB00002', 'PaymentDate' => '2026-12-24'], // in the app too
            ['CustomerID' => 4210000000001, 'BillMonth' => '2026-12-01', 'AmountPaid' => 60, 'MpesaRef' => 'SYNAB00003', 'PaymentDate' => '2026-12-26'], // after the app started
        ],
    ];
    app(PaymentService::class)->recordAndAllocate($this->bravo, null, '90.00', 'BANK', Carbon::parse('2026-12-25 11:00', 'Africa/Nairobi'), $this->admin, 'SYNAB 00002');
    $this->import = function (): array {
        $import = app(SheetHistoryImport::class);
        $matched = $import->match($import->rows($this->sheets), CarbonImmutable::parse('2026-12-24'));
        $import->save($matched);

        return $matched;
    };
});

it('takes the bills and payments from before the app, once each', function () {
    $matched = ($this->import)();
    ($this->import)(); // again: replaced, not doubled

    expect($matched)->toMatchArray(['later' => 2, 'inApp' => 1, 'corrected' => 1, 'problems' => []])
        ->and(DB::table('sheet_bills')->orderBy('id')->get(['customer_id', 'billing_period', 'total_charges', 'unpaid'])->map(fn ($r) => array_values((array) $r))->all())->toBe([
            [$this->alpha->id, '2026-11-01', '1000.00', '1000.00'], [$this->alpha->id, '2026-10-01', '1000.00', '300.00'], [$this->bravo->id, '2026-11-01', '400.00', '0.00'],
        ])
        ->and(DB::table('sheet_payments')->orderBy('id')->get(['paid_on', 'amount', 'date_corrected'])->map(fn ($r) => array_values((array) $r))->all())
        ->toBe([['2026-12-10', '700.00', false], ['2026-12-05', '400.00', true]]);
});

it('changes no balance, debt, bill, payment, text or regulator figure', function () {
    $accounts = app(AccountService::class);
    $state = fn (): array => [
        'balances' => [$accounts->accountBalance($this->alpha), $accounts->accountBalance($this->bravo)],
        'owed' => app(FinancialReports::class)->agedDebtTotals(),
        'overdue' => $accounts->overdueChargesQuery('2027-12-31', false)->get()->toArray(),
        'rows' => array_map(fn (string $t): int => DB::table($t)->count(), ['bills', 'payments', 'payment_allocations', 'account_adjustments', 'sms_messages', 'meter_readings']),
        'regulator' => app(FinancialReports::class)->billingAndCollections(12, CarbonImmutable::parse('2026-12-01')),
        'water' => app(WaterBalance::class)->months(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-12-01')),
    ];
    $before = $state();

    ($this->import)();

    expect(DB::table('sheet_bills')->count())->toBe(3)->and($state())->toEqual($before);
});

it('fills the charts for the months before the app', function () {
    ($this->import)();
    $months = [CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-11-01')];
    $water = app(WaterBalance::class)->withEarlier();

    expect(array_column($water->billing(...$months), 'billed'))->toBe(['1000.00', '1400.00'])
        ->and(array_column($water->billing(...$months), 'paid'))->toBe(['700.00', '400.00'])
        ->and(array_column($water->months(...$months), 'billed'))->toBe(['10.0000', '14.0000'])
        ->and(array_column($water->byZone($months[1]), 'm3', 'zone'))->toBe(['Belbur' => '10.0000', 'Gichobo' => '4.0000'])
        ->and(collect($water->usageBands($months[1]))->sum('bills'))->toBe(2)
        // December: 1,100 from the Sheet and the app's own 90.
        ->and(app(MoneyFlow::class)->month(CarbonImmutable::parse('2026-12-01')))->toMatchArray(['totalIn' => '1190.00'])
        ->and(collect(app(MoneyFlow::class)->history(CarbonImmutable::parse('2026-12-01'), 2))->pluck('in')->all())->toBe(['0.00', '1190.00']);
    $finance = collect(app(FinancialReports::class)->billingAndCollections(12, earlier: true))->keyBy(fn ($row) => $row['month']->format('Y-m'));
    expect($finance['2026-11']['water'])->toBe('1000.00')->and($finance['2026-12']['water'])->toBe('1400.00')->and($finance['2026-12']['collected'])->toBe('1190.00');
    $overview = app(AdminOverview::class)->data();
    expect($overview['collected'])->toBe('1190.00')->and(end($overview['history'])['month']->format('Y-m'))->toBe('2026-11')->and(end($overview['history'])['billed'])->toBe('1400.00');
});

it('uses the app\'s own bill where it has one for the same month', function () {
    ($this->import)();
    app(ReadingService::class)->record(MeterInstallation::query()->whereRelation('connection', 'customer_id', $this->alpha->id)->sole(), Carbon::parse('2026-11-01'), Carbon::parse('2026-12-03'), '37', $this->admin);

    $november = app(WaterBalance::class)->withEarlier()->billing(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-01'))[0];
    expect($november['bills'])->toBe(2)->and($november['billed'])->toBe('1100.00'); // the app's 700, and Bravo's 400
});

it('keeps the bills of a customer who has no connection in the app', function () {
    $customer = Customer::create(['customer_number' => 'H-3', 'legacy_customer_id' => '4210000000003', 'name' => 'Synthetic Charlie', 'status' => 'ACTIVE']);
    $this->sheets['Readings_Bills'][] = ($this->bill)(4210000000003, '0', '2026-11', '2026-12-02', 12, 14, 250, 0, 250, 0);

    expect(($this->import)()['problems'])->toBe([]);
    $november = CarbonImmutable::parse('2026-11-01');
    $water = app(WaterBalance::class)->withEarlier();
    expect($water->billing($november, $november)[0])->toMatchArray(['bills' => 3, 'billed' => '1650.00'])
        ->and($water->month($november))->toMatchArray(['billed' => '16.0000', 'connectionsBilled' => 3])
        ->and(array_column($water->byZone($november), 'connections', 'zone'))->toBe(['Belbur' => 1, 'Gichobo' => 1, 'No zone' => 1])
        ->and(collect(app(CustomerTimeline::class)->monthlyUse($customer))->where('billed', true)->pluck('consumption')->all())->toBe([2.0]);
});

it('shows a customer\'s months before the app on their page', function () {
    ($this->import)();

    expect(collect(app(CustomerTimeline::class)->monthlyUse($this->alpha))->where('billed', true)->pluck('consumption')->all())->toBe([10.0, 10.0]);
    Livewire::test('admin.customers.customer-overview', ['customerId' => $this->alpha->id])
        ->assertSee('October 2026: 10 cubic metres')->assertSee('Bill for November 2026')->assertSee('SYNAB00001 · Before the app (Google Sheet)')->set('kind', 'bill')->assertSee('Bill for October 2026')->assertDontSee('12:00');
    Livewire::test('admin.billing.account-bills', ['customerId' => $this->alpha->id])->assertSeeInOrder(['Before the app', 'Nov 2026', '20', '30', '10 m³', 'Oct 2026']);
    Livewire::test('admin.billing.account-payments', ['customerId' => $this->alpha->id])->assertSeeInOrder(['Before the app', '10 Dec 2026', 'SYNAB00001', 'Nov 2026'])->assertDontSee('SYNAB00003');
    foreach ([route('dashboard'), route('admin.reports.water', ['month' => '2026-11']), route('admin.money-flow'), route('admin.reports.finance', ['tab' => 'collections'])] as $url) {
        $this->get($url)->assertOk()->assertSee('Months before the app: from the Google Sheet.');
    }
});

it('says nothing about the Sheet when there is no history', function () {
    Livewire::test('admin.billing.account-bills', ['customerId' => $this->alpha->id])->assertDontSee('Before the app');
    $this->get(route('admin.money-flow'))->assertOk()->assertDontSee('from the Google Sheet');
});

it('saves nothing while a row has no customer, and only shows unless told to save', function () {
    $folder = sys_get_temp_dir().'/history-'.Str::random(8);
    mkdir($folder, 0700);
    try {
        $write = function () use ($folder): void {
            $writer = new Writer;
            $writer->openToFile($folder.'/book.xlsx');
            foreach ($this->sheets as $name => $rows) {
                $sheet = $name === 'Customers' ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName($name);
                $writer->addRow(Row::fromValues(array_keys($rows[0])));
                foreach ($rows as $row) {
                    $writer->addRow(Row::fromValues(array_values($row)));
                }
            }
            $writer->close();
        };
        $write();
        $this->artisan('history:prepare', ['workbook' => $folder.'/book.xlsx', 'output' => $folder.'/history.json'])->assertSuccessful();
        expect((string) file_get_contents($folder.'/history.json'))->not->toContain('Synthetic');
        $this->artisan('history:import', ['file' => $folder.'/history.json'])->expectsOutputToContain('Nothing saved yet')->assertSuccessful();
        expect(DB::table('sheet_bills')->count())->toBe(0);
        $this->artisan('history:import', ['file' => $folder.'/history.json', '--save' => true])->assertSuccessful();
        expect(DB::table('sheet_bills')->count())->toBe(3)->and(DB::table('sheet_payments')->count())->toBe(2)->and(Payment::query()->count())->toBe(1);

        $this->sheets['Payments_Log'][] = ['CustomerID' => 999, 'BillMonth' => '2026-11-01', 'AmountPaid' => 50, 'MpesaRef' => 'SYNAB00009', 'PaymentDate' => '2026-12-09'];
        $write();
        $this->artisan('history:prepare', ['workbook' => $folder.'/book.xlsx', 'output' => $folder.'/history.json'])->assertSuccessful();
        $this->artisan('history:import', ['file' => $folder.'/history.json', '--save' => true])->expectsOutputToContain('no such customer')->assertFailed();
        expect(DB::table('sheet_payments')->count())->toBe(2);
    } finally {
        array_map(unlink(...), glob($folder.'/*') ?: []);
        rmdir($folder);
    }
});

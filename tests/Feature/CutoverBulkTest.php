<?php

use App\Imports\Customers\GoLivePreparation;
use App\Jobs\ConfirmGoLiveSteps;
use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportResult;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\CutoverChecklist;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\CutoverService;
use App\Support\BusinessDate;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->batch = CustomerImportBatch::query()->create([
        'id' => (string) Str::uuid(), 'created_by' => $this->admin->id, 'source_name' => 'live.xlsx', 'source_type' => 'xlsx',
        'storage_path' => 'cutover/bulk.xlsx', 'source_checksum' => str_repeat('a', 64), 'policy_version' => 'customer-preview-v1',
        'status' => 'PREVIEWED', 'manifest_hash' => str_repeat('b', 64), 'summary' => ['total' => 4],
    ]);

    // An imported customer with one meter and, optionally, spreadsheet arrears.
    $this->imported = function (string $suffix, ?string $arrears, string $reading = '10.5000'): array {
        $customer = Customer::create(['customer_number' => "BULK-{$suffix}", 'name' => "Bulk {$suffix}", 'status' => 'ACTIVE', 'legacy_customer_id' => "91000000001{$suffix}"]);
        $connection = Connection::create(['connection_number' => "CON-BULK-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2024-08-09']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "M-BULK-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2024-08-09', 'initial_reading' => $reading, 'created_by' => $this->admin->id,
            // Read last week, as go-live:prepare dates it (an undated or old reading is kept out of the batch).
            'initial_reading_on' => BusinessDate::today()->subDays(7)->toDateString(),
        ]);
        $values = ['CustomerID' => $customer->legacy_customer_id, 'OpeningArrears' => $arrears];
        CustomerImportRow::query()->create([
            'batch_id' => $this->batch->id, 'source_row' => (int) $suffix + 3, 'category' => 'READY', 'legacy_customer_id' => $customer->legacy_customer_id,
            'fingerprint' => hash('sha256', $suffix), 'source_values' => $values, 'source_types' => [], 'normalized_values' => $values, 'issues' => [],
        ]);
        // This upload was imported: it created the customer (only such an upload's arrears count).
        CustomerImportResult::query()->create(['run_id' => (string) Str::uuid(), 'batch_id' => $this->batch->id, 'source_row' => (int) $suffix + 3,
            'legacy_customer_id' => $customer->legacy_customer_id, 'outcome' => CustomerImportResult::CREATED, 'customer_id' => $customer->id,
            'connection_id' => $installation->connection_id, 'messages' => [], 'imported_by' => $this->admin->id]); // (as the importer records it)

        return [$customer, $installation];
    };

    [$this->owes, $this->owesMeter] = ($this->imported)('01', '1500.25');
    [$this->credit, $this->creditMeter] = ($this->imported)('02', '-200.00');
    [$this->small, $this->smallMeter] = ($this->imported)('03', '40.00');
    [$this->missing, $this->missingMeter] = ($this->imported)('04', null);
    $this->actingAs($this->admin);
});

it('batches the steps that match the import and holds back everything that needs a decision', function () {
    $review = app(CutoverChecklist::class)->review(
        readingEdits: [$this->creditMeter->id => '12'],
        balanceEdits: [$this->small->id => '45.00', $this->owes->id => '1500.25'],
    );

    expect($review['balances'])->toBe([$this->owes->id => '1500.25'])
        ->and(array_keys($review['readings']))->toBe([$this->owesMeter->id])
        ->and($review['owed'])->toBe('1500.25')
        ->and($review['credit'])->toBe('0.00')
        // The control total is the whole import, whatever has been confirmed or edited.
        ->and($review['importedTotal'])->toBe('1340.25')
        ->and($review['missingArrears'])->toBe(1)
        // Missing amount first, then the largest balances.
        ->and(array_keys($review['attention']))->toBe([$this->missing->id, $this->credit->id, $this->small->id])
        ->and($review['attention'][$this->credit->id])->toBe(['Opening reading changed: give a reason and verify it on its own.'])
        ->and($review['attention'][$this->small->id])->toBe(['Opening balance changed from the spreadsheet.']);
});

it('confirms every matching step only once the spreadsheet total agrees', function () {
    $page = Livewire::test('admin.customers.cutover')
        ->set('balanceSource', 'LIVE workbook, 31 Oct 2026')
        ->assertSee('Confirm 6 matching steps');
    $fingerprint = app(CutoverChecklist::class)->review()['fingerprint'];

    $page->set('expectedTotal', '1,340.00')->assertSee('The totals do not agree')
        ->call('confirmMatching', $fingerprint)->assertHasErrors('expectedTotal');
    expect(CutoverEvent::count())->toBe(0);

    $page->set('expectedTotal', 'KES 1,340.25')->assertSee('The totals agree')
        ->call('confirmMatching', $fingerprint)->assertHasNoErrors()->assertDispatched('toast');

    // Three customers' balances and meters; the one with no spreadsheet amount is left whole for a decision.
    expect(CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)->pluck('customer_id')->sort()->values()->all())
        ->toBe([$this->owes->id, $this->credit->id, $this->small->id])
        ->and(CutoverEvent::query()->where('type', CutoverEvent::OPENING_READING)->count())->toBe(3)
        ->and(CutoverEvent::query()->where('recorded_by', $this->admin->id)->count())->toBe(6)
        ->and(app(AccountService::class)->accountBalance($this->owes))->toBe('1500.25')
        ->and(app(AccountService::class)->accountBalance($this->credit))->toBe('-200.00')
        ->and(AccountAdjustment::query()->where('customer_id', $this->missing->id)->exists())->toBeFalse();

    $page->assertSee('Nothing left to confirm in bulk.')
        ->set('show', 'attention')->assertSee('Bulk 04')->assertDontSee('Bulk 01')
        ->assertSee('No opening arrears in the import file');
});

it('refuses a batch that changed after it was reviewed', function () {
    $page = Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook')->set('expectedTotal', '1340.25');
    $fingerprint = app(CutoverChecklist::class)->review()['fingerprint'];

    // Someone confirms one balance by hand in the meantime.
    app(CutoverService::class)->confirmOpeningBalance($this->small, '40.00', now(), $this->admin, 'By hand');

    $page->call('confirmMatching', $fingerprint)->assertHasErrors('bulk');
    expect(CutoverEvent::count())->toBe(1);
});

it('lists steps that fail during the batch under Needs attention and confirms the rest', function () {
    $failing = $this->credit->id;
    app()->instance(CutoverService::class, new class(app(AccountAdjustmentService::class), $failing) extends CutoverService
    {
        public function __construct(AccountAdjustmentService $adjustments, private int $failing)
        {
            parent::__construct($adjustments);
        }

        public function confirmOpeningBalance(Customer $customer, string $amount, CarbonInterface $asOf, User $actor, string $reason, bool $postOverHandAdjustments = false, ?int $linkAdjustmentId = null): CutoverEvent
        {
            if ($customer->id === $this->failing) {
                throw ValidationException::withMessages(['openingBalance' => 'Simulated refusal.']);
            }

            return parent::confirmOpeningBalance($customer, $amount, $asOf, $actor, $reason, $postOverHandAdjustments, $linkAdjustmentId);
        }
    });

    $page = Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook')->set('expectedTotal', '1340.25');
    $page->call('confirmMatching', app(CutoverChecklist::class)->review()['fingerprint'])
        ->assertHasNoErrors()
        ->assertSet('show', 'attention')
        ->assertSee('Opening balance: Simulated refusal.');

    expect(CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)->count())->toBe(2)
        ->and(CutoverEvent::query()->where('customer_id', $failing)->where('type', CutoverEvent::OPENING_READING)->exists())->toBeTrue();
    // The failed customer stays out of later batches until it is confirmed by hand.
    expect(app(CutoverChecklist::class)->review(failures: $page->get('batchFailures'))['balances'])->toBe([]);
});

it('confirms readings alone without a total when every balance is done', function () {
    foreach ([$this->owes, $this->credit, $this->small, $this->missing] as $customer) {
        app(CutoverService::class)->confirmOpeningBalance($customer, '0', now(), $this->admin, 'By hand');
    }

    Livewire::test('admin.customers.cutover')
        ->assertDontSee('Spreadsheet arrears total')
        ->call('confirmMatching', app(CutoverChecklist::class)->review()['fingerprint'])
        ->assertHasNoErrors();

    expect(CutoverEvent::query()->where('type', CutoverEvent::OPENING_READING)->count())->toBe(4);
});

it('counts steps another administrator confirmed during the batch as done, not as needing attention', function () {
    $other = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    app()->instance(CutoverService::class, new class(app(AccountAdjustmentService::class), $other, $this->owes, $this->owesMeter) extends CutoverService
    {
        private bool $raced = false;

        public function __construct(AccountAdjustmentService $adjustments, private User $other, private Customer $owes, private MeterInstallation $owesMeter)
        {
            parent::__construct($adjustments);
        }

        public function verifyOpeningReading(MeterInstallation $installation, string $reading, User $actor, ?string $reason = null, ?string $seen = null, bool $firstVerify = false): CutoverEvent
        {
            if (! $this->raced) {
                // The other admin's bulk confirm gets to this customer first.
                $this->raced = true;
                parent::verifyOpeningReading($this->owesMeter, (string) $this->owesMeter->initial_reading, $this->other);
                parent::confirmOpeningBalance($this->owes, '1500.25', now(), $this->other, 'Other admin');
            }

            return parent::verifyOpeningReading($installation, $reading, $actor, $reason, $seen, $firstVerify);
        }
    });

    Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook')->set('expectedTotal', '1340.25')
        ->call('confirmMatching', app(CutoverChecklist::class)->review()['fingerprint'])
        ->assertHasNoErrors()
        ->assertSet('batchFailures', [])
        ->assertDispatched('toast', type: 'success', message: 'Confirmed 4 go-live steps. 2 were already confirmed by another administrator meanwhile.');
});

it('keeps a customer with adjustments typed by hand under Needs attention after a reload', function () {
    app(AccountAdjustmentService::class)->record($this->owes, 'DEBIT_ADJUSTMENT', '1500.25', now(), $this->admin, 'Typed before go-live');

    $review = app(CutoverChecklist::class)->review();
    expect($review['balances'])->not->toHaveKey($this->owes->id)
        ->and(implode(' ', $review['attention'][$this->owes->id]))->toContain(CutoverService::HAND_QUESTION);

    // A fresh page (another admin, or after a reload) offers the choice on the row.
    Livewire::test('admin.customers.cutover')->set('show', 'attention')->assertSee('Which adjustment is the opening balance?');
});

it('keeps an inactive customer with a sheet balance under Needs attention, out of the bulk batch', function () {
    $this->owes->update(['status' => 'INACTIVE']);

    $review = app(CutoverChecklist::class)->review();
    expect($review['balances'])->not->toHaveKey($this->owes->id)
        ->and(implode(' ', $review['attention'][$this->owes->id]))->toContain('is inactive');
});

it('refuses a bulk confirm dated over a year back on the date field, confirming nothing', function () {
    $fingerprint = app(CutoverChecklist::class)->review()['fingerprint'];

    Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook')->set('expectedTotal', '1340.25')
        ->set('balanceAsOf', now()->subYears(10)->toDateString())
        ->call('confirmMatching', $fingerprint)->assertHasErrors('balanceAsOf');
    expect(CutoverEvent::count())->toBe(0);
});

it('confirms the matching steps in the background, and says so until it is done', function () {
    Queue::fake();
    $page = Livewire::test('admin.customers.cutover')->set('balanceSource', 'LIVE workbook, 31 Oct 2026')->set('expectedTotal', 'KES 1,340.25');
    $fingerprint = app(CutoverChecklist::class)->review()['fingerprint'];

    $page->call('confirmMatching', $fingerprint)->assertHasNoErrors()
        ->assertSee('Confirming the matching go-live steps in the background')
        ->call('confirmMatching', $fingerprint)->assertDispatched('toast', type: 'warning', message: 'Confirming is already running: this page shows the result when it finishes.');
    Queue::assertPushed(ConfirmGoLiveSteps::class, 1);
    expect(CutoverEvent::count())->toBe(0);

    // The worker runs it; the page, polling, shows the result.
    Queue::pushed(ConfirmGoLiveSteps::class)->first()->handle(app(CutoverService::class));
    $page->call('showBulkResult')->assertDispatched('toast', type: 'success', message: 'Confirmed 6 go-live steps.')
        ->assertDontSee('Confirming the matching go-live steps in the background');
    expect(CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)->count())->toBe(3);
});

it('keeps undated and old opening readings out of the batch, and asks a reason to keep an old one', function () {
    // Owes: read 60 days ago (the live sheet's OpeningReading was June's). Credit: no date (an older import file).
    $old = BusinessDate::today()->subDays(60);
    $this->owesMeter->update(['initial_reading_on' => $old->toDateString()]);
    $this->creditMeter->update(['initial_reading_on' => null]);

    $review = app(CutoverChecklist::class)->review();
    expect(array_keys($review['readings']))->toBe([$this->smallMeter->id])
        ->and($review['attention'][$this->owes->id])->toBe(['Opening reading dated '.$old->format('j M Y').', more than 35 days ago. Not read since? Keep it with a reason: its first bill covers every month since. Billed after that date? Enter that latest billed reading.'])
        ->and($review['attention'][$this->credit->id])->toBe(['Opening reading has no date in the import file: check it is the meter\'s latest reading, then verify it on its own.'])
        // Their balances wait too: a customer needing attention is confirmed by hand.
        ->and(array_keys($review['balances']))->toBe([$this->small->id]);

    // The page says when each was read.
    Livewire::test('admin.customers.cutover')
        ->assertSee('Read '.$old->format('j M Y').': over 35 days ago. Keep it with a reason if not read since, or enter the latest billed reading.')
        ->assertSee('No reading date in the import file: check it is the latest billed reading.')
        ->assertSee('Read '.BusinessDate::today()->subDays(7)->format('j M Y'));

    // Kept as it stands only with a reason; an undated one can be verified on its own.
    $cutover = app(CutoverService::class);
    expect(fn () => $cutover->verifyOpeningReading($this->owesMeter, '10.5000', $this->admin))->toThrow(ValidationException::class, 'more than 35 days ago')
        ->and($cutover->verifyOpeningReading($this->owesMeter, '10.5000', $this->admin, 'Meter checked 14 Nov: unchanged (house empty)')->reason)->toBe('Meter checked 14 Nov: unchanged (house empty)')
        ->and($cutover->verifyOpeningReading($this->creditMeter, '10.5000', $this->admin)->confirmed_value)->toBe('10.5000')
        // Kept: the first bill covers every month since that reading.
        ->and($this->owesMeter->refresh()->initial_reading_on->toDateString())->toBe($old->toDateString());
});

it('dates an old opening reading replaced on the checklist today, and a recent one fixed for a typo keeps its date', function () {
    $this->owesMeter->update(['initial_reading_on' => BusinessDate::today()->subDays(60)->toDateString()]);
    $cutover = app(CutoverService::class);

    $cutover->verifyOpeningReading($this->owesMeter, '18.2500', $this->admin, 'Latest billed reading, October');
    $cutover->verifyOpeningReading($this->smallMeter, '10.0500', $this->admin, 'Typo in the sheet');

    expect($this->owesMeter->refresh()->initial_reading_on->toDateString())->toBe(BusinessDate::today()->toDateString())
        ->and($this->smallMeter->refresh()->initial_reading_on->toDateString())->toBe(BusinessDate::today()->subDays(7)->toDateString());
});

it('starts from the note the last balance was confirmed with, so one more row needs no retyping', function () {
    Livewire::test('admin.customers.cutover')->assertSet('balanceSource', '');

    app(CutoverService::class)->confirmOpeningBalance($this->owes, '1400.25', now(), $this->admin, 'LIVE workbook, go-live:prepare 20 Nov — differs from the spreadsheet (KES 1,500.25): paid 100 on 19 Nov');

    // (Without the "differs" part: that was about one customer.)
    Livewire::test('admin.customers.cutover')->assertSet('balanceSource', 'LIVE workbook, go-live:prepare 20 Nov');
});

it('shows how the Sheet makes up a balance the import left blank, and fills in the one chosen', function () {
    Storage::fake('customer-imports');
    $row = array_replace(array_fill_keys(GoLivePreparation::REPORT_HEADERS, ''), ['CustomerID' => $this->missing->legacy_customer_id, 'LatestReadingMonth' => '2026-11',
        'LastBillArrears' => '-2395.00', 'LastBill' => '1054.13', 'LastBillPaid' => '0.00', 'SheetRunningBalance' => '-1340.87', 'CalculatedBalance' => '-1500.00']);
    $csv = fn (array $headers): string => implode(',', $headers)."\n".implode(',', array_map(fn (string $h): string => $row[$h], $headers))."\n";
    Storage::disk('customer-imports')->put($this->batch->id.'/reconciliation.csv', $csv(GoLivePreparation::REPORT_HEADERS));

    Livewire::test('admin.customers.cutover')
        ->assertSee('The Sheet gives two balances.')
        ->assertSee('Use -1,340.87')->assertSee('arrears -2,395.00 + bill 1,054.13 − paid 0.00')
        ->assertSee('Use -1,500.00')
        ->set('openingBalances.'.$this->missing->id, '-1340.87')
        ->assertSet('openingBalances.'.$this->missing->id, '-1340.87');

    // A reconciliation kept before the last bill was part of it still gives both balances.
    Storage::disk('customer-imports')->put($this->batch->id.'/reconciliation.csv', $csv(array_values(array_diff(GoLivePreparation::REPORT_HEADERS, ['LastBillArrears', 'LastBill', 'LastBillPaid']))));
    Livewire::test('admin.customers.cutover')->assertSee('Use -1,340.87')->assertDontSee('+ bill');

    // No reconciliation (a CSV was imported): as before.
    Storage::disk('customer-imports')->delete($this->batch->id.'/reconciliation.csv');
    Livewire::test('admin.customers.cutover')->assertDontSee('The Sheet gives two balances.')->assertSee('not given');
});

<?php

use App\Health\DataHealth;
use App\Models\Activity;
use App\Models\Bill;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\OfflineReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReadingReversal;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillCheckExport;
use App\Queries\CustomerTimeline;
use App\Queries\LedgerExport;
use App\Services\AccountService;
use App\Services\BillCheckService;
use App\Services\EstimationService;
use App\Services\LedgerSealService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterRereadService;
use App\Services\OfflineReadingService;
use App\Services\PaymentService;
use App\Services\ReadingReversalService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// A reading recorded by mistake is taken back with its bill (ReadingReversalService). Prompted by a reading
// recorded on a real customer during a demonstration (21 Dec 2026), which took SQL on the server to undo.

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-12-21 08:40:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Office Admin']);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->admin);
    // 100 a m³ and 100 standing: a month of 10 m³ is 1,100.00.
    $this->tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'RV-1', 'name' => 'Reversal Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $this->connection = Connection::create(['connection_number' => 'RV-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->meter = MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'RV-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $this->read = fn (string $month, string $value, string $purpose = 'BILLING') => app(ReadingService::class)
        ->record($this->meter, Carbon::parse($month.'-01'), Carbon::parse($month.'-28')->min(now()), $value, $this->admin, readingPurpose: $purpose);
    $this->pay = fn (string $amount, string $ref) => app(PaymentService::class)->recordAndAllocate($this->customer, null, $amount, 'CASH', now(), $this->admin, $ref);
    $this->service = app(ReadingReversalService::class);
    $this->reverse = fn (Bill|MeterReading $of, string $reason = 'Recorded during a demonstration') => $this->service
        ->reverse($of instanceof Bill ? $of->meterReading : $of, $this->admin, $reason);
    $this->refusal = function (MeterReading $reading): string {
        try {
            ($this->reverse)($reading);
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        }

        return 'not refused';
    };
    $this->balance = fn (): string => app(AccountService::class)->accountBalance($this->customer);
    /** Every money table as it stands, to show that a refusal or a preview changed nothing. */
    $this->books = fn (): array => collect(['meter_readings', 'bills', 'payment_allocations', 'payment_allocation_adjustments', 'sms_messages', 'activity_log', 'reading_reversals'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    /** Integrity checks with something to report. */
    $this->faults = fn (): array => collect(app(DataHealth::class)->all())->filter(fn ($check) => $check->audience() === 'integrity')
        ->filter(fn ($check) => $check->query()->exists())->map(fn ($check) => $check->key())->values()->all();
});

it('takes back the reading and its bill, so the month can be read again from the same start', function () {
    ($this->read)('2026-10', '10');
    $before = ($this->balance)();
    $bill = ($this->read)('2026-11', '40.0234');

    $reversal = ($this->reverse)($bill);

    expect(MeterReading::query()->whereDate('billing_period', '2026-11-01')->exists())->toBeFalse()
        ->and(Bill::query()->whereKey($bill->id)->exists())->toBeFalse()
        ->and(($this->balance)())->toBe($before)
        ->and($reversal->bill_number)->toBe($bill->bill_number)->and($reversal->reading_value)->toBe('40.0234')
        ->and($reversal->reversed_by)->toBe($this->admin->id)->and($reversal->reason)->toBe('Recorded during a demonstration')
        ->and($reversal->reversed_at->equalTo(now()))->toBeTrue()
        ->and(($this->faults)())->toBe([]);

    // Read again: the same bill as if the mistake had never been made.
    $again = ($this->read)('2026-11', '15');
    expect($again->previous_reading)->toBe('10.0000')->and($again->total_charges)->toBe('600.00')
        ->and($again->months_covered)->toBe(1)->and($again->bill_number)->toBe($bill->bill_number)
        ->and(($this->faults)())->toBe([]);
});

it('keeps everything it removed exactly as it was', function () {
    $bill = ($this->read)('2026-11', '40.0234');
    ($this->pay)('300.00', 'RCPT-1');
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '20.5', $this->admin, 'Misread the dial');
    $rows = fn (string $table, string $column, int $id) => DB::table($table)->where($column, $id)->orderBy('id')->get()
        ->map(fn ($row) => array_map(fn ($v) => $v === null ? null : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v), (array) $row))->all();
    $expected = [
        'reading' => $rows('meter_readings', 'id', $bill->meter_reading_id)[0], 'bill' => $rows('bills', 'id', $bill->id)[0],
        'corrections' => $rows('meter_reading_corrections', 'meter_reading_id', $bill->meter_reading_id),
        'bill_revisions' => $rows('bill_revisions', 'bill_id', $bill->id), 'payment_allocations' => $rows('payment_allocations', 'bill_id', $bill->id),
    ];

    $kept = ($this->reverse)($bill)->fresh()->snapshot;

    foreach ($expected as $part => $was) {
        expect($kept[$part])->toEqual($was);
    }
    expect($kept['bill']['total_charges'])->toBe('2150.00')->and($kept['reading']['reading_value'])->toBe('20.5000')
        ->and($kept['corrections'])->toHaveCount(1)->and($kept['bill_revisions'])->toHaveCount(1)
        ->and(DB::table('meter_reading_corrections')->count() + DB::table('bill_revisions')->count())->toBe(0);
});

it('gives money paid on the bill to the other unpaid charges first, and keeps the rest as credit', function () {
    ($this->pay)('1500.00', 'RCPT-1');                  // paid ahead
    $november = ($this->read)('2026-11', '10');         // 1,100.00, paid from it
    $second = Connection::create(['connection_number' => 'RV-CON-2', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $other = MeterInstallation::create(['connection_id' => $second->id, 'meter_id' => Meter::create(['meter_number' => 'RV-M-2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $unpaid = app(ReadingService::class)->record($other, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-28'), '9', $this->admin); // 1,000.00
    expect($november->fresh()->status)->toBe('PAID')->and($unpaid->fresh()->status)->toBe('PARTIALLY_PAID');

    $reversal = ($this->reverse)($november);

    $payment = Payment::query()->sole();
    expect($reversal->released_amount)->toBe('1100.00')->and($unpaid->fresh()->status)->toBe('PAID')
        ->and($payment->amount)->toBe('1500.00')->and($payment->reversed_at)->toBeNull()     // the payment itself is untouched
        ->and((string) PaymentAllocation::query()->sum('amount'))->toBe('1000.00')
        ->and(($this->balance)())->toBe('-500.00')                                             // 1,000 owed, 1,500 paid
        ->and(($this->faults)())->toBe([]);
    // The credit then pays the month when it is read again.
    expect(($this->read)('2026-11', '3')->fresh()->status)->toBe('PAID');
});

it('does not send a text about the bill that has not gone out yet', function (string $status) {
    $bill = ($this->read)('2026-11', '10');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => $status]);

    expect($this->service->preview($bill->meterReading))->toMatchArray(['waiting_texts' => 1, 'texted' => false, 'refused' => null]);
    $reversal = ($this->reverse)($bill);

    expect($text->fresh()->status)->toBe(SmsMessage::SKIPPED)->and($text->fresh()->error)->toContain('the reading was reversed')
        ->and($text->fresh()->skip_reason)->toBe('other')->and($reversal->customer_texted)->toBeFalse();
})->with([SmsMessage::HELD, SmsMessage::QUEUED, SmsMessage::PAUSED, SmsMessage::FAILED]);

it('says when the customer already had the text, and leaves that text as it is', function () {
    $bill = ($this->read)('2026-11', '10');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::DELIVERED]);

    expect($this->service->preview($bill->meterReading)['texted'])->toBeTrue()
        ->and(($this->reverse)($bill)->customer_texted)->toBeTrue()
        ->and($text->fresh()->status)->toBe(SmsMessage::DELIVERED);
});

it('waits while a text about the bill is being sent', function () {
    $bill = ($this->read)('2026-11', '10');
    SmsMessage::query()->where('subject', 'bill:'.$bill->id)->update(['status' => SmsMessage::SENDING]);
    expect(($this->refusal)($bill->meterReading))->toContain('being sent at this moment');
    expect(Bill::query()->whereKey($bill->id)->exists())->toBeTrue();
});

it('withdraws the job to read the meter again', function () {
    $bill = ($this->read)('2026-11', '10');
    $job = app(MeterRereadService::class)->raise($bill, 'Far above usual.', $this->admin);
    ($this->reverse)($bill);
    expect($job->fresh()->status)->toBe('CANCELLED');
});

it('refuses, changing nothing, where other records depend on the reading', function (Closure $arrange, string $why) {
    $reading = $arrange->call($this);
    $books = ($this->books)();

    expect(($this->refusal)($reading))->toContain($why)
        ->and($this->service->preview($reading)['refused'])->toContain($why)
        ->and(($this->books)())->toBe($books);
})->with([
    'a later month is billed' => [function () {
        $october = ($this->read)('2026-10', '10');
        ($this->read)('2026-11', '20');

        return $october->meterReading;
    }, 'November 2026 is already billed'],
    'the month is closed' => [function () {
        $bill = ($this->read)('2026-10', '10');
        BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED']);

        return $bill->meterReading;
    }, 'October 2026 is closed'],
    'the meter was replaced' => [function () {
        $bill = ($this->read)('2026-11', '10');
        $this->meter->update(['removed_at' => '2026-12-01', 'final_reading' => '10']);

        return $bill->meterReading;
    }, 'replaced or retired'],
    'the connection is closed' => [function () {
        $bill = ($this->read)('2026-11', '10');
        $this->connection->update(['status' => 'CLOSED']);

        return $bill->meterReading;
    }, 'connection is closed'],
    'an early payment discount was given' => [function () {
        $this->tariff->update(['early_discount_percent' => '2', 'early_discount_days' => 7]);
        $bill = ($this->read)('2026-11', '10');
        ($this->pay)('1100.00', 'RCPT-EARLY');
        expect(DB::table('account_adjustments')->where('bill_id', $bill->id)->exists())->toBeTrue();

        return $bill->meterReading;
    }, 'early payment discount'],
]);

it('is for administrators only, and needs a reason', function () {
    $reading = ($this->read)('2026-11', '10')->meterReading;
    expect(fn () => $this->service->reverse($reading, $this->agent, 'Recorded by mistake'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->reverse($reading, $this->admin, '  no '))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->reverse($reading, $this->admin, str_repeat('a', 501)))->toThrow(ValidationException::class)
        ->and(MeterReading::query()->count())->toBe(1);
});

it('does not act on what was reviewed before the money on the bill changed, nor twice', function () {
    $reading = ($this->read)('2026-11', '10')->meterReading;
    $state = $this->service->preview($reading)['state'];
    ($this->pay)('200.00', 'RCPT-1');
    expect(fn () => $this->service->reverse($reading, $this->admin, 'Recorded by mistake', $state))->toThrow(ValidationException::class, 'changed meanwhile');

    ($this->reverse)($reading);
    expect(($this->refusal)($reading))->toContain('no longer there')->and(ReadingReversal::query()->count())->toBe(1);
});

it('previews without changing anything', function () {
    $bill = ($this->read)('2026-11', '10');
    ($this->pay)('200.00', 'RCPT-1');
    $books = ($this->books)();
    expect($this->service->preview($bill->meterReading))->toMatchArray(['refused' => null, 'value' => '10', 'month' => 'November 2026',
        'bill_number' => $bill->bill_number, 'total' => '1100.00', 'paid' => '200.00', 'lowered_estimates' => []])
        ->and(($this->books)())->toBe($books);
});

it('reverses a check reading alone, beside a billed one', function () {
    $bill = ($this->read)('2026-11', '10');
    ($this->read)('2026-12', '12', 'MONITORING');
    $check = MeterReading::query()->where('reading_purpose', 'MONITORING')->sole();

    $reversal = ($this->reverse)($check);

    expect($reversal->bill_id)->toBeNull()->and($reversal->released_amount)->toBe('0.00')
        ->and($bill->fresh()->total_charges)->toBe('1100.00')->and(MeterReading::query()->sole()->id)->toBe($bill->meter_reading_id);
});

it('reverses an estimate, and says when the reading had lowered one', function () {
    ($this->read)('2026-08', '10');
    ($this->read)('2026-09', '20');
    $estimate = app(EstimationService::class)->estimate($this->connection, Carbon::parse('2026-10-01'), $this->admin); // 30
    $november = ($this->read)('2026-11', '25');                                                                       // lowers October to 25
    expect($estimate->fresh()->current_reading)->toBe('25.0000')
        ->and($this->service->preview($november->meterReading)['lowered_estimates'])->toBe(['October 2026']);

    ($this->reverse)($november);
    expect($estimate->fresh()->current_reading)->toBe('25.0000')->and(($this->faults)())->toBe([]);
    ($this->reverse)($estimate);
    expect(Bill::query()->count())->toBe(2)->and(($this->faults)())->toBe([]);
});

it('does not bill the reading again when the phone that took it sends it a second time', function () {
    $input = ['uuid' => '0198c0de-0000-7000-8000-000000000001', 'connection_id' => $this->connection->id, 'installation_id' => $this->meter->id,
        'reading' => '10', 'read_at' => '2026-12-21T08:30:00+03:00', 'notes' => null, 'confirmed_high_use' => true];
    $offline = app(OfflineReadingService::class)->receive($this->agent, $input, null);
    expect($offline->status)->toBe(OfflineReading::SAVED);

    ($this->reverse)(MeterReading::query()->sole());
    $again = app(OfflineReadingService::class)->receive($this->agent, $input, null);

    expect($again->status)->toBe(OfflineReading::DISCARDED)->and($again->held_reason)->toContain('reversed by the office')
        ->and(MeterReading::query()->count())->toBe(0);
});

it('shows on the customer\'s page and in the activity log, with who and why', function () {
    ($this->reverse)(($this->read)('2026-11', '10'));
    $entry = Activity::query()->where('action', 'reading reversed')->sole();
    expect($entry->actor_id)->toBe($this->admin->id)->and($entry->subject_type)->toBe('Connection')
        ->and($entry->description)->toContain('November 2026')->toContain('Recorded during a demonstration')
        ->and(app(CustomerTimeline::class)->for($this->customer)->pluck('title')->filter(fn ($title) => str_contains($title, 'reversed'))->all())->toHaveCount(1);
});

describe('the Reading corrections screen', function () {
    it('shows what reversing does, asks why, and then lists it', function () {
        $bill = ($this->read)('2026-11', '10');
        ($this->pay)('200.00', 'RCPT-1');

        Livewire::test('admin.readings.correct-reading')->call('selectReading', $bill->meter_reading_id)
            ->assertSee('Reverse this reading')
            ->call('reviewReversal')->assertDispatched('modal-show', name: 'confirm-reversal')
            ->assertSee($bill->bill_number)->assertSee('1,100.00')->assertSeeText('was paid on this bill')->assertSeeText('will not be sent')
            ->call('reverseReading')->assertHasErrors('reversalReason')
            ->set('reversalReason', 'Recorded during a demonstration')
            ->call('reverseReading')->assertHasNoErrors()
            ->assertSet('readingId', null)->assertSet('errorMessage', '')
            ->assertSeeText('November 2026 can be read again')->assertSeeText('Recently reversed readings')->assertSeeText('Office Admin');

        expect(Bill::query()->count())->toBe(0);
    });

    it('says why a reading cannot be reversed instead of asking', function () {
        $october = ($this->read)('2026-10', '10');
        ($this->read)('2026-11', '20');
        Livewire::test('admin.readings.correct-reading')->call('selectReading', $october->meter_reading_id)
            ->call('reviewReversal')->assertNotDispatched('modal-show')->assertSeeText('cannot be reversed')->assertSeeText('November 2026 is already billed');
    });

    it('does nothing without a review first, or for a meter agent', function () {
        $bill = ($this->read)('2026-11', '10');
        Livewire::test('admin.readings.correct-reading')->call('selectReading', $bill->meter_reading_id)
            ->set('reversalReason', 'Straight to it')->call('reverseReading')->assertNotSet('errorMessage', '');
        expect(Bill::query()->count())->toBe(1);
        $this->actingAs($this->agent);
        Livewire::test('admin.readings.correct-reading')->assertForbidden();
    });
});

describe('the independent checks', function () {
    beforeEach(function () {
        $this->ledger = function (string $night): array {
            $stream = fopen('php://memory', 'w+b');
            app(LedgerExport::class)->write($stream, $night);
            rewind($stream);

            return json_decode((string) stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
        };
        /** Uses the real bill-checker. One before 0.5.0 ignores reversals: skipped, until deploy/rust-tools.versions names a later one. */
        $this->checker = function (): void {
            $binary = getenv('BILL_CHECKER_BINARY');
            if ($binary === false || ! is_executable($binary)) {
                $this->markTestSkipped('BILL_CHECKER_BINARY is not set to a built bill-checker.');
            }
            $report = json_decode(Process::input('{"format":4,"tariffs":[],"bills":[]}')->run([$binary, '--json', '-'])->output(), true);
            if (! isset($report['reversals_checked'])) {
                $this->markTestSkipped('This bill-checker is older than 0.5.0 and does not check reversals.');
            }
            config(['billing.bill_checker_binary' => $binary]);
        };
    });

    it('exports a reversed bill to the seal exactly as before it was reversed', function () {
        $bill = ($this->read)('2026-11', '40.0234');
        $was = collect(($this->ledger)('2026-12-21')['records'])->firstWhere('key', 'bill:'.$bill->id);
        ($this->reverse)($bill);
        $export = ($this->ledger)('2026-12-21');
        expect(collect($export['records'])->firstWhere('key', 'bill:'.$bill->id))->toBe($was)->and($export['records'])->toHaveCount(1);
    });

    it('does not take a reversal for tampering, but still finds the kept copy changed or a bill deleted by hand', function () {
        $binary = getenv('LEDGER_SEAL_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('LEDGER_SEAL_BINARY is not set to a built ledger-seal.');
        }
        config(['data-health.ledger_seal_binary' => $binary, 'monitoring.alert_phones' => '']);
        $night = function (string $day): int {
            $this->travelTo(Carbon::parse($day.' 23:30', 'Africa/Nairobi'));

            return app(LedgerSealService::class)->seal()['findings'];
        };
        $october = ($this->read)('2026-10', '10');
        $november = ($this->read)('2026-11', '20');
        expect($night('2026-12-21'))->toBe(0);

        // Corrected, then reversed, before the next seal: both are the app's own doing.
        $this->travelTo(Carbon::parse('2026-12-22 10:00', 'Africa/Nairobi'));
        app(MeterReadingCorrectionService::class)->correct($november->meterReading, '18', $this->admin, 'Misread the dial');
        ($this->reverse)($november);
        expect($night('2026-12-22'))->toBe(0)->and($night('2026-12-23'))->toBe(0);

        DB::table('reading_reversals')->update(['snapshot' => DB::raw("jsonb_set(snapshot, '{bill,total_charges}', '\"1.00\"')")]);
        expect($night('2026-12-24'))->toBe(1);
        DB::table('bills')->where('id', $october->id)->delete();
        expect($night('2026-12-25'))->toBe(1);
    });

    it('lists reversals for the bill checker, with no names or payment references', function () {
        ($this->read)('2026-10', '10');
        ($this->pay)('1500.00', 'RCPT-1');
        $bill = ($this->read)('2026-11', '40.0234');
        $exported = collect(iterator_to_array(app(BillCheckExport::class)->bills(null), false))->firstWhere('id', $bill->id);
        ($this->reverse)($bill);
        $listed = app(BillCheckExport::class)->reversals();

        expect($listed)->toHaveCount(1)->and($listed[0])->toMatchArray(['bill_id' => $bill->id, 'connection_id' => $this->connection->id, 'meter_installation_id' => $this->meter->id,
            'billing_period' => '2026-11-01', 'previous_reading' => '10.0000', 'reading_value' => '40.0234', 'paid' => ['400.00'], 'released_amount' => '400.00'])
            // The kept bill reads exactly as the live one did.
            ->and($listed[0]['bill'])->toEqual(array_intersect_key($exported, $listed[0]['bill']))->toHaveCount(17)
            ->and(json_encode($listed))->not->toContain('RCPT-1')->not->toContain('Reversal Customer');
    });

    it('has bill-checker find a bill that still counts from a reversed reading', function () {
        ($this->checker)();
        ($this->read)('2026-10', '10');
        ($this->reverse)(($this->read)('2026-11', '40'));
        $again = ($this->read)('2026-11', '50');
        expect(app(BillCheckService::class)->run())->toBe(0);

        // By hand, behind the app: started from the reversed reading, as if it had been left in place.
        DB::table('bills')->where('id', $again->id)->update(['previous_reading' => '40', 'consumption' => '10', 'consumption_charge' => '1000', 'total_charges' => '1100']);
        app(BillCheckService::class)->run();
        $found = app(DataHealth::class)->get('bill_checker')->query()->get();
        expect($found->pluck('record_id')->all())->toBe([$again->id.':starts_from_reversed'])
            ->and($found[0]->actual)->toBe('Starts from the reversed reading 40.0000');
    });
    it('has bill-checker work each reversal out again: step tariff, levy, minimum charge and part payment', function () {
        ($this->checker)();
        $this->tariff->update(['band_mode' => 'STEPPED', 'minimum_charge' => '900.00']);
        $this->tariff->brackets()->delete();
        $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => '13.9999', 'rate_per_m3' => '100.55']);
        $this->tariff->brackets()->create(['min_consumption' => 14, 'max_consumption' => null, 'rate_per_m3' => '150.35']);
        DB::table('tariff_levies')->insert(['tariff_schedule_id' => $this->tariff->id, 'name' => 'Sewerage levy', 'percent' => '7.5', 'position' => 1]);
        ($this->reverse)(($this->read)('2026-10', '40.0234'));        // both steps and the levy
        ($this->reverse)(($this->read)('2026-10', '0.5'));            // topped up to the minimum
        ($this->pay)('333.33', 'RCPT-1');
        ($this->reverse)(($this->read)('2026-10', '27.9999'));        // part paid
        $checks = fn (): array => app(DataHealth::class)->get('bill_checker')->query()->orderBy('record_id')->get()
            ->map(fn ($row) => [$row->expected, $row->actual, (int) $row->customer_id])->all();

        expect(app(BillCheckService::class)->run())->toBe(0)->and($checks())->toBe([]);

        // One cent too much given back, then a kept charge changed: each found, named, and linked to the customer.
        $last = ReadingReversal::query()->latest('id')->firstOrFail();
        DB::table('reading_reversals')->where('id', $last->id)->update(['released_amount' => '333.34']);
        expect(app(BillCheckService::class)->run())->toBe(1)
            ->and($checks())->toBe([['Given back: 333.33', 'Given back: 333.34', $this->customer->id]]);
        DB::table('reading_reversals')->where('id', $last->id)->update(['released_amount' => '333.33',
            'snapshot' => DB::raw("jsonb_set(snapshot, '{bill,total_charges}', '\"1000.00\"')")]);
        app(BillCheckService::class)->run();
        expect($checks())->toHaveCount(1)->and($checks()[0][1])->toBe('Kept bill: total_charges 1000.00');
        app(BillCheckService::class)->keep([]);
        expect($checks())->toBe([]);
    });
});

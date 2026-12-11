<?php

use App\Health\DataHealth;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\LedgerExport;
use App\Services\LedgerSealService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// Tamper-evident money records (ledger-seal; owner's choice 3 Dec 2026): sealed nightly, fingerprint texted.

beforeEach(function () {
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-12 23:30:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false, 'sms.send.payment_received' => false, 'monitoring.alert_phones' => '0712345678']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'LS-1', 'name' => 'Ledger Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'LS-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'LS-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $this->bill = app(ReadingService::class)->record($meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '10', $this->admin);
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '500.00', 'CASH', now(), $this->admin, 'RCPT-LS-1');
    $this->binary = function (): string {
        $binary = getenv('LEDGER_SEAL_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('LEDGER_SEAL_BINARY is not set to a built ledger-seal.');
        }
        config(['data-health.ledger_seal_binary' => $binary]);

        return $binary;
    };
    $this->night = function (string $at) {
        $this->travelTo(Carbon::parse($at, 'Africa/Nairobi'));

        return app(LedgerSealService::class)->seal();
    };
    $this->texts = fn () => SmsMessage::query()->where('kind', 'system_alert')->where('subject', 'like', 'ledger:%')->orderBy('id')->pluck('body')->all();
});

it('exports each record\'s money facts only, the earlier nights, and the bills corrected since the last seal', function () {
    $stream = fopen('php://memory', 'w+b');
    app(LedgerExport::class)->write($stream, '2026-11-12');
    rewind($stream);
    $export = json_decode((string) stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(1)->and($export['days'])->toBe([])->and($export['explained'])->toBe([])
        ->and(array_column($export['records'], 'key'))->toBe(['bill:'.$this->bill->id, 'payment:'.DB::table('payments')->value('id')])
        ->and(array_keys($export['records'][0]['fields']))->not->toContain('status')
        ->and($export['records'][0]['fields']['total_charges'])->toBe('1100.00');
});

it('seals each night, texts the fingerprint to staff, and finds nothing when only the app changed things', function () {
    ($this->binary)();
    $first = ($this->night)('2026-11-12 23:30');
    expect($first['chain_ok'])->toBeTrue()->and($first['findings'])->toBe(0)->and($first['texted'])->toBe(1)
        ->and(($this->texts)()[0])->toBe('Belbur ledger 12 Nov 2026: '.$first['fingerprint'].'. Changed outside the app: none.');

    // The next day: a correction through the app (its trail, a bill revision), and a new payment.
    $this->travelTo(Carbon::parse('2026-11-13 10:00', 'Africa/Nairobi'));
    app(MeterReadingCorrectionService::class)->correct($this->bill->meterReading, '9', $this->admin, 'Misread the dial');
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '100.00', 'CASH', now(), $this->admin, 'RCPT-LS-2');
    $second = ($this->night)('2026-11-13 23:30');

    expect($second['findings'])->toBe(0)->and($second['fingerprint'])->not->toBe($first['fingerprint'])
        ->and(DB::table('ledger_seal_days')->count())->toBe(2)
        // Once a night: running it again changes nothing.
        ->and(app(LedgerSealService::class)->seal())->toBeNull();
});

it('finds a record changed directly in the database, and says so in the text and on the data health page', function () {
    ($this->binary)();
    ($this->night)('2026-11-12 23:30');
    DB::table('bills')->where('id', $this->bill->id)->update(['total_charges' => '110.00']); // no revision: not the app
    $night = ($this->night)('2026-11-13 23:30');

    expect($night['findings'])->toBe(1)
        ->and(($this->texts)()[1])->toBe('Belbur ledger 13 Nov 2026: '.$night['fingerprint'].'. Changed outside the app: 1. See System health.')
        ->and(app(DataHealth::class)->get('ledger_changed_outside_app')->query()->pluck('reference')->all())->toBe(['bill:'.$this->bill->id]);
});

// ledger-seal reports a change once, so the latest night alone would drop it after a day.
it('keeps showing a change made outside the app for 30 days, not only until the next seal', function () {
    $seal = fn (string $on, array $findings) => DB::table('ledger_seal_days')->insert(['sealed_on' => $on, 'root' => str_repeat('a', 64),
        'fingerprint' => 'AAAA-AAAA', 'changes' => '{}', 'findings' => json_encode($findings), 'records' => 1, 'chain_ok' => true, 'created_at' => now()]);
    $shown = fn () => app(DataHealth::class)->get('ledger_changed_outside_app')->query()->pluck('reference')->all();
    $seal('2026-11-12', [['key' => 'payment:7', 'kind' => 'changed', 'sealed_on' => '2026-11-01']]);
    $seal('2026-11-13', []);

    $this->travelTo(Carbon::parse('2026-11-14 09:00', 'Africa/Nairobi'));
    expect($shown())->toBe(['payment:7']);
    $this->travelTo(Carbon::parse('2026-12-11 09:00', 'Africa/Nairobi'));
    expect($shown())->toBe(['payment:7']);
    $this->travelTo(Carbon::parse('2026-12-12 09:00', 'Africa/Nairobi'));
    expect($shown())->toBe([]);
});

it('finds a rewritten history, and the text says so', function () {
    ($this->binary)();
    ($this->night)('2026-11-12 23:30');
    ($this->night)('2026-11-13 23:30');
    // Someone hides an edit by rewriting the first night's sealed hash for the bill.
    $first = DB::table('ledger_seal_days')->orderBy('sealed_on')->first();
    $changes = json_decode((string) $first->changes, true);
    $changes['bill:'.$this->bill->id] = str_repeat('0', 64);
    DB::table('ledger_seal_days')->where('id', $first->id)->update(['changes' => json_encode($changes)]);
    $night = ($this->night)('2026-11-14 23:30');

    expect($night['chain_ok'])->toBeFalse()
        ->and(last(($this->texts)()))->toContain('WARNING: earlier records were rewritten from 12 Nov 2026')
        ->and(app(DataHealth::class)->get('ledger_changed_outside_app')->query()->pluck('reference')->all())->toContain('chain');
});

it('keeps nothing from a report it cannot trust, and does nothing without the tool', function () {
    // A stand-in tool in a folder of its own (CI has no other: it must not rely on one made by hand).
    $folder = storage_path('framework/testing/ledger-fake-'.bin2hex(random_bytes(4)));
    mkdir($folder, 0700, true);
    $fake = $folder.'/fake-seal';
    file_put_contents($fake, "#!/bin/sh\necho '{\"sealed_on\":\"2026-11-12\",\"root\":\"nothex\"}'\n");
    chmod($fake, 0755);
    try {
        config(['data-health.ledger_seal_binary' => $fake]);
        expect(fn () => app(LedgerSealService::class)->seal())->toThrow(RuntimeException::class, 'cannot keep')
            ->and(DB::table('ledger_seal_days')->count())->toBe(0);
    } finally {
        @unlink($fake);
        @rmdir($folder);
    }

    config(['data-health.ledger_seal_binary' => '/nonexistent/ledger-seal']);
    $this->artisan('ledger:seal')->expectsOutputToContain('ledger-seal is not installed')->assertSuccessful();
});

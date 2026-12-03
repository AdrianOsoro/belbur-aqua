<?php

use App\Health\DataHealth;
use App\Models\AccountAdjustment;
use App\Models\ApprovalRequest;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\StaffActionsExport;
use App\Services\AccountAdjustmentService;
use App\Services\AccountSettlementService;
use App\Services\ApprovalService;
use App\Services\AuditPatternService;
use App\Services\DataHealthService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\TariffService;
use App\Support\Staff;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Staff actions for audit-patterns (belbur-aqua-rust), and what it finds shown on the data health page, to
 * administrators only. With AUDIT_PATTERNS_BINARY set to a built audit-patterns, the whole run is tested on actions
 * made through the app's own services.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false, 'billing.approval_threshold' => '5000.00']);
    $this->alice = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Alice Wanjiru', 'email' => 'alice@example.test']);
    $this->bob = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Bob Otieno', 'email' => 'bob@example.test']);
    $this->system = Staff::automatic();
    $tariff = TariffSchedule::create(['name' => 'Flat', 'effective_from' => '2025-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->alice->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    // A customer with a fitted meter (started at 1000); its October reading, when given, recorded by $by.
    $this->customer = function (?string $october = null, ?User $by = null) use (&$n): Customer {
        $n++;
        $customer = Customer::create(['customer_number' => "AP-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "AP-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2025-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "AP-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2025-01-01', 'initial_reading' => '1000.0000', 'created_by' => $this->alice->id]);
        if ($october !== null) {
            app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), $october, $by ?? $this->alice);
        }

        return $customer;
    };
    $this->reading = fn (Customer $customer): MeterReading => MeterReading::query()
        ->whereHas('meterInstallation.connection', fn ($q) => $q->where('customer_id', $customer->id))->latest('id')->firstOrFail();
    $this->binary = function (): string {
        $binary = getenv('AUDIT_PATTERNS_BINARY');
        if ($binary === false || ! is_executable($binary)) {
            $this->markTestSkipped('AUDIT_PATTERNS_BINARY is not set to a built audit-patterns.');
        }
        config(['data-health.audit_patterns_binary' => $binary]);

        return $binary;
    };
});

it('exports what staff did through the app by user id and role only, in Nairobi time and cents', function () {
    $customer = ($this->customer)('1015', $this->alice);
    // A correction made at Reading corrections, late in the evening (Nairobi).
    $this->travelTo(Carbon::parse('2026-11-20 22:30:00', 'Africa/Nairobi'));
    $correction = app(MeterReadingCorrectionService::class)->correct(($this->reading)($customer), '1012', $this->alice, 'Dial misread on the round');
    $this->travelTo(Carbon::parse('2026-11-21 09:00:00', 'Africa/Nairobi'));
    // A credit, and a large write-off Alice asked for and Bob approved (carried out in Bob's name).
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '250.50', CarbonImmutable::parse('2026-11-21'), $this->alice, 'Goodwill after the burst main');
    app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '8000.00', CarbonImmutable::parse('2026-11-21'), $this->alice, 'Arrears from the old system');
    $request = app(ApprovalService::class)->request('WRITE_OFF', $customer, '6000.00', 'Customer died, estate has no assets', $this->alice);
    app(ApprovalService::class)->approve($request, $this->bob);
    // A payment Bob recorded and moved the next morning, and one recorded automatically (M-Pesa) that he reversed.
    $paid = app(PaymentService::class)->recordAndAllocate($customer, null, '1500.00', 'CASH', CarbonImmutable::parse('2026-11-21 09:00', 'Africa/Nairobi'), $this->bob, 'RCPT-1');
    $auto = app(PaymentService::class)->recordAndAllocate($customer, null, '700.00', 'MPESA', CarbonImmutable::parse('2026-11-21 09:00', 'Africa/Nairobi'), $this->system, 'QK11AA22BB');
    $this->travelTo(Carbon::parse('2026-11-22 08:15:00', 'Africa/Nairobi'));
    $other = ($this->customer)();
    app(PaymentReversalService::class)->transfer($paid, $other, $this->bob, 'Paid for the neighbour');
    app(PaymentReversalService::class)->reverse($auto, $this->bob, 'Sent twice by M-Pesa');

    $stream = fopen('php://memory', 'w+b');
    expect(app(StaffActionsExport::class)->write($stream))->toBe(2);
    rewind($stream);
    $json = (string) stream_get_contents($stream);
    $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($export)->toMatchArray(['format' => 1, 'from' => '2026-08-24', 'to' => '2026-11-22', 'approval_threshold_cents' => 500000])
        ->and(collect($export['staff'])->map(fn ($s) => [$s['user_id'], $s['role'], $s['active']])->all())
        ->toBe([[$this->alice->id, 'ADMIN', true], [$this->bob->id, 'ADMIN', true]])
        ->and($export['staff'][0]['work'])->toMatchArray(['readings' => 1, 'adjustments' => 2, 'corrections' => 1])
        // The moved payment's new copy is not a payment Bob recorded.
        ->and($export['staff'][1]['work'])->toMatchArray(['payments' => 1, 'adjustments' => 1]);

    expect($export['corrections'])->toBe([[
        'id' => $correction->id, 'by' => $this->alice->id, 'at' => '2026-11-20T22:30:00', 'kind' => 'manual',
        'previous' => 10_150_000, 'corrected' => 10_120_000, 'bill_change_cents' => -30000,
    ]]);
    expect(collect($export['adjustments'])->map(fn ($a) => [$a['by'], $a['approved_by'], $a['kind'], $a['amount_cents'], $a['customer'], $a['at']])->all())->toBe([
        [$this->alice->id, null, 'credit', 25050, 'AP-1', '2026-11-21T09:00:00'],
        [$this->alice->id, null, 'debit', 800000, 'AP-1', '2026-11-21T09:00:00'],
        [$this->alice->id, $this->bob->id, 'write_off', 600000, 'AP-1', '2026-11-21T09:00:00'],
    ]);
    expect(collect($export['reversals'])->map(fn ($r) => [$r['payment_id'], $r['recorded_by'], $r['recorded_at'], $r['by'], $r['at'], $r['moved'], $r['amount_cents']])->all())->toBe([
        [$paid->id, $this->bob->id, '2026-11-21T09:00:00', $this->bob->id, '2026-11-22T08:15:00', true, 150000],
        [$auto->id, null, '2026-11-21T09:00:00', $this->bob->id, '2026-11-22T08:15:00', false, 70000],
    ]);
    // No names, emails or phone numbers; nothing for the automatic account.
    expect($json)->not->toContain('Alice')->not->toContain('example.test')->not->toContain('0712345678')->not->toContain('Customer 1')
        ->and(collect($export['staff'])->pluck('user_id'))->not->toContain($this->system->id);
});

it('counts an estimate trued up by recording a reading as such, not as a choice made at Reading corrections', function () {
    $customer = ($this->customer)();
    $installation = MeterInstallation::query()->whereHas('connection', fn ($q) => $q->where('customer_id', $customer->id))->sole();
    foreach (['2026-06-01' => '1010', '2026-07-01' => '1020', '2026-08-01' => '1030'] as $month => $value) {
        app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->day(28), $value, $this->alice);
    }
    // September estimated (about 10 m³), then October read at 1032: September is lowered to it.
    app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-09-01'), $this->alice);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '1032', $this->bob);

    $export = app(StaffActionsExport::class)->build();
    expect(collect($export['corrections'])->map(fn ($c) => [$c['kind'], $c['by']])->all())->toBe([['estimate_true_up', $this->bob->id]]);
});

it('leaves out early payment discounts, which are earned by paying, not given by the one who recorded the payment', function () {
    // 2% of the water charge off when paid in full within 7 days (TariffService, as the tariff page makes it),
    // in place of the flat tariff.
    TariffSchedule::query()->update(['effective_to' => '2025-12-31']);
    app(TariffService::class)->create('Discount', Carbon::parse('2026-01-01'), null, '0', 15,
        [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '100']], $this->alice, 'DOMESTIC', 'WHOLE', null, [], '2', 7);
    $customer = ($this->customer)('1015', $this->alice);
    app(PaymentService::class)->recordAndAllocate($customer, null, '1500.00', 'CASH', CarbonImmutable::parse('2026-11-20 10:00', 'Africa/Nairobi'), $this->bob, 'RCPT-9');
    expect(AccountAdjustment::query()->where('category', AccountAdjustment::EARLY_DISCOUNT)->where('created_by', $this->bob->id)->count())->toBe(1);

    expect(app(StaffActionsExport::class)->build()['adjustments'])->toBe([]);
});

it('keeps what audit-patterns found and shows it to administrators with the names, replacing the last run', function () {
    $finding = fn (User $user, string $kind, int $cents = 845000) => [
        'user_id' => $user->id, 'kind' => $kind, 'detail' => "Detail for {$kind}.", 'reasons' => ['First reason.', 'Worth a look.'],
        'money_cents' => $cents, 'events' => 12, 'evidence' => ['events' => 12],
    ];
    $service = app(AuditPatternService::class);

    expect($service->keep(['format' => 1, 'findings' => [$finding($this->alice, 'many_credits', 1050), $finding($this->bob, 'after_hours'), ['user_id' => 999999] + $finding($this->bob, 'quick_reversals')]]))->toBe(2);
    $rows = app(DataHealthService::class)->findings('staff_patterns');
    expect(collect($rows->items())->map(fn ($r) => [$r->record_id, $r->reference, $r->expected, $r->actual, $r->customer_id])->all())->toBe([
        [$this->bob->id.':after_hours:2026-11', 'Bob Otieno (administrator)', 'Changes to money at night · KES 8,450.00 involved', 'Detail for after_hours. First reason. Worth a look.', null],
        [$this->alice->id.':many_credits:2026-11', 'Alice Wanjiru (administrator)', 'Many credits or write-offs · KES 10.50 involved', 'Detail for many_credits. First reason. Worth a look.', null],
    ]);
    expect(app(DataHealth::class)->get('staff_patterns')->link($rows->items()[0]))
        ->toBe(['label' => 'Their activity', 'url' => route('admin.activity.index', ['actor' => $this->bob->id])]);

    // The next run replaces it.
    expect($service->keep(['format' => 1, 'findings' => [$finding($this->alice, 'split_under_threshold')]]))->toBe(1)
        ->and(DB::table('staff_pattern_findings')->pluck('kind')->all())->toBe(['split_under_threshold']);
});

it('refuses a report it cannot read, whole, and keeps the last good findings', function (array $report) {
    $service = app(AuditPatternService::class);
    $good = ['user_id' => $this->alice->id, 'kind' => 'many_credits', 'detail' => 'Gave 12 credits.', 'reasons' => ['Worth a look.'], 'money_cents' => 100, 'events' => 12, 'evidence' => []];
    $service->keep(['format' => 1, 'findings' => [$good]]);

    $bad = fn (array $change) => ['format' => 1, 'findings' => [$good, array_merge($good, ['kind' => 'after_hours'], $change)]];
    $report = $report === [] ? ['format' => 2, 'findings' => []] : $bad($report);
    expect(fn () => $service->keep($report))->toThrow(RuntimeException::class);
    expect(DB::table('staff_pattern_findings')->pluck('kind')->all())->toBe(['many_credits']);
})->with([
    'another format' => [[]],
    'an unknown kind' => [['kind' => 'suspicious']],
    'no staff id' => [['user_id' => '7']],
    'money as a float' => [['money_cents' => 12.5]],
    'negative money' => [['money_cents' => -1]],
    'no events' => [['events' => 0]],
    'an empty detail' => [['detail' => '  ']],
    'reasons not a list' => [['reasons' => 'Worth a look.']],
    'an empty reason' => [['reasons' => ['Worth a look.', '']]],
    'no reasons' => [['reasons' => []]],
    'no evidence' => [['evidence' => 'none']],
    'the same finding twice' => [['kind' => 'many_credits']],
]);

it('does nothing, and says so, while audit-patterns is not installed', function () {
    config(['data-health.audit_patterns_binary' => '/nonexistent/audit-patterns']);

    $this->artisan('audit:find-patterns')->expectsOutputToContain('audit-patterns is not installed')->assertSuccessful();
    expect(app(AuditPatternService::class)->run())->toBeNull()
        ->and(DB::table('automation_runs')->where('automation', 'audit:find-patterns')->exists())->toBeFalse();
});

it('lets the other administrator, not the one it is about, mark a finding as OK', function () {
    app(AuditPatternService::class)->keep(['format' => 1, 'findings' => [[
        'user_id' => $this->alice->id, 'kind' => 'many_credits', 'detail' => 'Gave 12 credits.', 'reasons' => ['Worth a look.'], 'money_cents' => 100, 'events' => 12, 'evidence' => [],
    ]]]);
    $this->artisan('data-health:scan')->assertSuccessful();
    $record = $this->alice->id.':many_credits:2026-11';

    Livewire::actingAs($this->alice)->test('admin.reports.data-health')->call('selectCheck', 'staff_patterns')
        ->assertSee('Alice Wanjiru (administrator)')->assertSee('Their activity')
        ->call('startAcknowledging', $record)->set('reason', 'I handle the disputes')->call('acknowledge')
        ->assertHasErrors(['reason']);
    expect(DB::table('data_health_acknowledgements')->count())->toBe(0);

    Livewire::actingAs($this->bob)->test('admin.reports.data-health')->call('selectCheck', 'staff_patterns')
        ->call('startAcknowledging', $record)->set('reason', 'Alice handles the disputes by arrangement')->call('acknowledge')
        ->assertHasNoErrors();
    expect(DB::table('data_health_acknowledgements')->where('record_id', $record)->value('acknowledged_by'))->toBe($this->bob->id);

    // Meter agents never see the data health page.
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.reports.data-health'))->assertForbidden();
});

it('finds an administrator lowering many readings, from corrections made through the app (with the real audit-patterns)', function () {
    ($this->binary)();
    // Alice reads ten meters and then lowers each reading at Reading corrections; Bob does a hundred other things
    // (customers added) and lowers none.
    $customers = [];
    for ($i = 0; $i < 10; $i++) {
        $customers[] = ($this->customer)('1015', $this->alice);
    }
    $this->actingAs($this->bob);
    for ($i = 0; $i < 100; $i++) {
        Customer::create(['customer_number' => "BOB-{$i}", 'name' => "Added {$i}", 'status' => 'ACTIVE']);
    }
    auth()->logout();
    $lower = fn (Customer $customer) => app(MeterReadingCorrectionService::class)->correct(($this->reading)($customer), '1012', $this->alice, 'Dial misread on the round');

    // Nine say nothing: too few to mean anything.
    foreach (array_slice($customers, 0, 9) as $customer) {
        $lower($customer);
    }
    $this->artisan('audit:find-patterns')->expectsOutputToContain('Staff actions: 0 worth a look.')->assertSuccessful();

    // The tenth is a pattern worth a look.
    $lower($customers[9]);
    $this->artisan('audit:find-patterns')->expectsOutputToContain('Staff actions: 1 worth a look.')->assertSuccessful();

    $found = DB::table('staff_pattern_findings')->sole();
    expect([$found->user_id, $found->kind, $found->events, $found->money])->toBe([$this->alice->id, 'many_downward_corrections', 10, '3000.00'])
        ->and($found->detail)->toBe('Lowered 10 meter readings by correcting them between 22 August 2026 and 20 November 2026; the bills went down by KES 3,000 in all.')
        ->and(json_decode($found->reasons, true)[0])->toContain('against 0 for every 100 by the other administrators (0 in 100)')
        ->and(DB::table('automation_runs')->where('automation', 'audit:find-patterns')->latest('id')->value('summary'))->toBe('Staff actions: 1 worth a look.');

    $row = app(DataHealthService::class)->findings('staff_patterns')->items()[0];
    expect($row->reference)->toBe('Alice Wanjiru (administrator)')
        ->and($row->expected)->toBe('Many readings lowered · KES 3,000.00 involved');
});

it('finds write-offs split under the approval limit, made through the app (with the real audit-patterns)', function () {
    ($this->binary)();
    $settle = app(AccountSettlementService::class);
    foreach ([['3000.00', '2500.00'], ['4000.00', '1500.00']] as $parts) {
        $customer = ($this->customer)();
        app(AccountAdjustmentService::class)->record($customer, 'OPENING_BALANCE', '9000.00', CarbonImmutable::parse('2026-10-01'), $this->alice, 'Opening balance');
        foreach ($parts as $part) {
            $settle->writeOff($customer, $part, 'Customer cannot pay, agreed with the owner', $this->alice);
            $this->travel(1)->day();
        }
    }
    // Under the limit, so no approval was asked for: each went through at once.
    expect(ApprovalRequest::query()->count())->toBe(0);

    $this->artisan('audit:find-patterns')->expectsOutputToContain('Staff actions: 1 worth a look.')->assertSuccessful();

    $found = DB::table('staff_pattern_findings')->sole();
    expect([$found->user_id, $found->kind, $found->events, $found->money])->toBe([$this->alice->id, 'split_under_threshold', 4, '11000.00'])
        ->and(json_decode($found->reasons, true)[0])->toBe('AP-1: 2 write-offs of KES 3,000 and KES 2,500 on 20 November 2026 and 21 November 2026.');
});

it('keeps the last good findings when audit-patterns fails', function () {
    $dir = storage_path('framework/testing/audit-patterns-'.uniqid());
    mkdir($dir, 0755, true);
    file_put_contents($dir.'/audit-patterns', "#!/bin/sh\necho 'audit-patterns: something broke' >&2\nexit 2\n");
    chmod($dir.'/audit-patterns', 0755);
    config(['data-health.audit_patterns_binary' => $dir.'/audit-patterns']);
    app(AuditPatternService::class)->keep(['format' => 1, 'findings' => [[
        'user_id' => $this->alice->id, 'kind' => 'many_credits', 'detail' => 'Gave 12 credits.', 'reasons' => ['Worth a look.'], 'money_cents' => 100, 'events' => 12, 'evidence' => [],
    ]]]);

    try {
        expect(fn () => $this->artisan('audit:find-patterns')->run())->toThrow(RuntimeException::class, 'audit-patterns failed (exit 2): audit-patterns: something broke');
    } finally {
        unlink($dir.'/audit-patterns');
        rmdir($dir);
    }
    expect(DB::table('staff_pattern_findings')->count())->toBe(1)
        ->and(DB::table('automation_runs')->where('automation', 'audit:find-patterns')->value('failed'))->toBeTrue();
});

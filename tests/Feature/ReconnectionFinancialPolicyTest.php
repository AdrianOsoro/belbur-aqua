<?php

use App\Models\AccountAdjustment;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Services\ConnectionStatusService;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create([
        'customer_number' => 'RECON-CUSTOMER', 'name' => 'Reconnection customer', 'status' => 'ACTIVE',
    ]);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'RECON-CONNECTION', 'status' => 'DISCONNECTED', 'connected_at' => '2026-01-01',
    ]);
    $this->service = app(ReconnectionService::class);
    $this->payments = app(PaymentService::class);
    $this->debit = fn (string $amount = '500.00', string $date = '2026-01-01') => AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
        'type' => 'DEBIT_ADJUSTMENT', 'amount' => $amount, 'adjustment_date' => $date,
        'reason' => 'Opening water arrears', 'created_by' => $this->admin->id,
    ]);
    $this->pay = fn (string $amount, ?ReconnectionRequest $request = null, ?string $key = null) => $this->payments->recordAndAllocate(
        $this->customer, null, $amount, 'CASH', Carbon::today(), $this->admin,
        operationKey: $key, reconnectionRequest: $request, allocationReason: $request ? 'Fee targeted by administrator' : null,
    );
});

it('resumes one request and leaves requests and approvals disconnected', function () {
    $request = $this->service->request($this->connection, $this->admin);
    expect($this->service->request($this->connection, $this->admin)->id)->toBe($request->id)
        ->and(ReconnectionRequest::count())->toBe(1)
        ->and($request->fee_amount)->toBe('1000.00')
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
    ($this->pay)('1000.00', $request);
    $this->service->approve($request, $this->admin);
    expect($request->fresh()->status)->toBe('APPROVED')
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and(ConnectionStatusEvent::count())->toBe(0);
});

it('records aggregate water arrears beyond the single charge money limit exactly', function () {
    ($this->debit)('6000000000.01');
    ($this->debit)('6000000000.01');
    $request = $this->service->request($this->connection, $this->admin);
    $this->service->approve($request, $this->admin, true, true, 'Explicit approval with full arrears retained');

    expect($request->latestApproval->water_arrears)->toBe('12000000000.02')
        ->and($request->latestApproval->fee_outstanding)->toBe('1000.00')
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('targets fee without erasing water debt and never reuses its receipt as water credit', function () {
    $debit = ($this->debit)();
    $request = $this->service->request($this->connection, $this->admin);
    $payment = ($this->pay)('1000.00', $request, 'fee-receipt');
    expect($this->service->feeOutstanding($request))->toBe('0.00')
        ->and($payment->allocations()->sum('amount'))->toBe('1000.00')
        ->and(DB::table('payment_allocations')->where('account_adjustment_id', $debit->id)->count())->toBe(0);
    $this->payments->applyCustomerCredit($this->customer);
    expect(DB::table('payment_allocations')->where('account_adjustment_id', $debit->id)->count())->toBe(0);
    expect(fn () => $this->service->approve($request, $this->admin))->toThrow(ValidationException::class);
    $audit = DB::table('payment_allocation_operations')->sole();
    expect($audit->allocated_by)->toBe($this->admin->id)
        ->and($audit->allocation_mode)->toBe('ADMIN_TARGET')
        ->and($audit->reason)->toBe('Fee targeted by administrator');
    expect(($this->pay)('1000.00', $request, 'fee-receipt')->id)->toBe($payment->id)
        ->and(Payment::count())->toBe(1);
});

it('applies target excess to older debt before retaining residual credit', function () {
    $debit = ($this->debit)();
    $request = $this->service->request($this->connection, $this->admin);
    $payment = ($this->pay)('1750.00', $request);
    expect($this->service->feeOutstanding($request))->toBe('0.00')
        ->and($payment->allocations()->where('account_adjustment_id', $debit->id)->sole()->amount)->toBe('500.00')
        ->and($payment->allocations()->sum('amount'))->toBe('1500.00');
    $later = ($this->debit)('300.00', Carbon::today()->toDateString());
    $this->payments->applyCustomerCredit($this->customer);
    expect($payment->allocations()->where('account_adjustment_id', $later->id)->sole()->amount)->toBe('250.00')
        ->and($payment->allocations()->sum('amount'))->toBe('1750.00');
});

it('orders mixed charges by date type and id and receipts by paid date and id', function () {
    $first = ($this->debit)('100.00', Carbon::today()->toDateString());
    $second = ($this->debit)('100.00', Carbon::today()->toDateString());
    $request = $this->service->request($this->connection, $this->admin);
    $late = Payment::create([
        'payment_number' => 'P-L-'.Str::uuid(), 'customer_id' => $this->customer->id,
        'amount' => '150.00', 'method' => 'CASH', 'paid_at' => Carbon::today(),
        'recorded_by' => $this->admin->id,
    ]);
    $early = Payment::create([
        'payment_number' => 'P-E-'.Str::uuid(), 'customer_id' => $this->customer->id,
        'amount' => '100.00', 'method' => 'CASH', 'paid_at' => Carbon::yesterday(),
        'recorded_by' => $this->admin->id,
    ]);
    $this->payments->applyCustomerCredit($this->customer);
    expect($early->allocations()->sole()->account_adjustment_id)->toBe($first->id)
        ->and($late->allocations()->where('account_adjustment_id', $second->id)->sole()->amount)->toBe('100.00')
        ->and($late->allocations()->where('reconnection_request_id', $request->id)->sole()->amount)->toBe('50.00')
        ->and($this->service->feeOutstanding($request))->toBe('950.00');
});

it('requires independent financial exceptions and records append only approval snapshots', function () {
    ($this->debit)();
    $request = $this->service->request($this->connection, $this->admin);
    expect(fn () => $this->service->approve($request, $this->admin, true, false, 'Water debt exception'))->toThrow(ValidationException::class);
    expect(fn () => $this->service->approve($request, $this->admin, false, true, 'Fee exception'))->toThrow(ValidationException::class);
    expect(fn () => $this->service->approve($request, $this->admin, true, true, ' '))->toThrow(ValidationException::class);
    $this->service->approve($request, $this->admin, true, true, 'Emergency restoration');
    $snapshot = $request->approvals()->sole();
    expect($snapshot->water_arrears)->toBe('500.00')
        ->and($snapshot->fee_outstanding)->toBe('1000.00')
        ->and($snapshot->allow_water_arrears)->toBeTrue()
        ->and($snapshot->allow_unpaid_fee)->toBeTrue()
        ->and($snapshot->approved_by)->toBe($this->admin->id)
        ->and($snapshot->approved_at)->not->toBeNull();
    ($this->pay)('1500.00');
    $this->service->approve($request, $this->admin);
    expect($request->approvals()->count())->toBe(2)
        ->and($request->latestApproval->water_arrears)->toBe('0.00')
        ->and($snapshot->fresh()->water_arrears)->toBe('500.00');
});

it('rechecks new water debt and fee releases at confirmation', function () {
    $request = $this->service->request($this->connection, $this->admin);
    $payment = ($this->pay)('1000.00', $request);
    $this->service->approve($request, $this->admin);
    $debit = ($this->debit)();
    expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    $this->service->approve($request, $this->admin, true, false, 'Water debt approved');
    $payment->allocations()->sole()->update(['amount' => '0.00']);
    expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and(ConnectionStatusEvent::count())->toBe(0);
    // Released allocation identity can be topped up, without double spending.
    $id = $payment->allocations()->sole()->id;
    $this->payments->allocateReconnection($payment, $request, '1000.00', $this->admin, 'Restore released fee', 'restore-fee');
    expect($payment->allocations()->sole()->id)->toBe($id)
        ->and(DB::table('payment_allocations')->where('account_adjustment_id', $debit->id)->count())->toBe(0);
    $event = $this->service->confirm($request, Carbon::today(), $this->admin);
    expect($this->service->confirm($request, Carbon::today(), $this->admin)->id)->toBe($event->id)
        ->and(ConnectionStatusEvent::count())->toBe(1)
        ->and($this->connection->fresh()->status)->toBe('ACTIVE')
        ->and($request->fresh()->status_event_id)->toBe($event->id)
        ->and($debit->fresh()->amount)->toBe('500.00');
});

it('rejects stale or inactive administrators and never allows the legacy bypass', function () {
    $request = $this->service->request($this->connection, $this->admin);
    $this->service->approve($request, $this->admin, false, true, 'Fee waived for emergency');
    User::query()->whereKey($this->admin->id)->update(['role' => 'METER_AGENT']);
    expect(fn () => $this->service->approve($request, $this->admin, false, true, 'Stale admin'))->toThrow(ValidationException::class);
    expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    expect(fn () => ($this->pay)('1000.00', $request))->toThrow(RuntimeException::class);
    User::query()->whereKey($this->admin->id)->update(['role' => 'ADMIN', 'active' => false]);
    expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    expect(fn () => app(ConnectionStatusService::class)->reconnect($this->connection, Carbon::today(), '0.00', $this->admin))->toThrow(ValidationException::class);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('rolls back receipt allocation and ledger together if audit persistence fails', function () {
    $request = $this->service->request($this->connection, $this->admin);
    DB::statement("ALTER TABLE payment_allocation_operations ADD CONSTRAINT test_reject_policy_operation CHECK (allocation_mode != 'ADMIN_TARGET')");
    try {
        expect(fn () => ($this->pay)('1000.00', $request, 'rollback-fee'))->toThrow(QueryException::class);
    } finally {
        DB::statement('ALTER TABLE payment_allocation_operations DROP CONSTRAINT test_reject_policy_operation');
    }
    expect(Payment::count())->toBe(0)
        ->and($request->paymentAllocations()->count())->toBe(0)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0)
        ->and($this->service->feeOutstanding($request))->toBe('1000.00');
});

it('rolls back confirmed state when status event persistence fails', function () {
    $request = $this->service->request($this->connection, $this->admin);
    ($this->pay)('1000.00', $request);
    $this->service->approve($request, $this->admin);
    DB::statement("ALTER TABLE connection_status_events ADD CONSTRAINT test_reject_reconnection_event CHECK (event_type != 'RECONNECTION')");
    try {
        expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(QueryException::class);
    } finally {
        DB::statement('ALTER TABLE connection_status_events DROP CONSTRAINT test_reject_reconnection_event');
    }
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($request->fresh()->status)->toBe('APPROVED')
        ->and($request->fresh()->status_event_id)->toBeNull()
        ->and(ConnectionStatusEvent::count())->toBe(0);
});

it('settles historical fee ownership but rejects restoring service to a transferred connection', function () {
    $request = $this->service->request($this->connection, $this->admin);
    ($this->pay)('600.00', $request);
    $this->service->approve($request, $this->admin, allowUnpaidFee: true, reason: 'Documented unpaid-fee exception');
    $other = Customer::create(['name' => 'New owner', 'status' => 'ACTIVE']);
    $this->connection->update(['customer_id' => $other->id]);
    expect(fn () => $this->service->confirm($request, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    ($this->pay)('400.00', $request);
    expect(fn () => $this->payments->recordAndAllocate(
        $other, null, '10.00', 'CASH', Carbon::today(), $this->admin, reconnectionRequest: $request,
    ))->toThrow(RuntimeException::class);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and(ConnectionStatusEvent::count())->toBe(0)
        ->and(Payment::count())->toBe(2)
        ->and($this->service->feeOutstanding($request))->toBe('0.00');
});

it('replays targeted existing credit safely and fingerprints its actor and reason', function () {
    $request = $this->service->request($this->connection, $this->admin);
    $payment = Payment::create([
        'payment_number' => 'P-R-'.Str::uuid(), 'customer_id' => $this->customer->id,
        'amount' => '1000.00', 'method' => 'CASH', 'paid_at' => Carbon::today(),
        'recorded_by' => $this->admin->id,
    ]);
    $this->payments->allocateReconnection($payment, $request, '1000.00', $this->admin, 'Fee payment', 'existing-fee');
    $this->payments->allocateReconnection($payment, $request, '1000.00', $this->admin, 'Fee payment', 'existing-fee');
    expect($request->paymentAllocations()->sole()->amount)->toBe('1000.00')
        ->and(DB::table('payment_allocation_operations')->count())->toBe(1);
    expect(fn () => $this->payments->allocateReconnection($payment, $request, '1000.00', $this->admin, 'Changed reason', 'existing-fee'))->toThrow(RuntimeException::class);
});

it('rolls back fee assessment and automatic allocation together on ledger failure', function () {
    $payment = Payment::create([
        'payment_number' => 'P-A-'.Str::uuid(), 'customer_id' => $this->customer->id,
        'amount' => '1000.00', 'method' => 'CASH', 'paid_at' => Carbon::today(),
        'recorded_by' => $this->admin->id,
    ]);
    DB::statement("ALTER TABLE payment_allocation_operations ADD CONSTRAINT test_reject_fifo_assessment CHECK (allocation_mode != 'FIFO')");
    try {
        expect(fn () => $this->service->request($this->connection, $this->admin))->toThrow(QueryException::class);
    } finally {
        DB::statement('ALTER TABLE payment_allocation_operations DROP CONSTRAINT test_reject_fifo_assessment');
    }
    expect(ReconnectionRequest::count())->toBe(0)
        ->and($payment->allocations()->count())->toBe(0)
        ->and(DB::table('payment_allocation_operations')->count())->toBe(0)
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

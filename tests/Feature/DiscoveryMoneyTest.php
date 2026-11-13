<?php

use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Queries\CashUp;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\CashDepositService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Discovery tests deliberately assert the expected safe behavior, including unfixed defects.
// All data is synthetic; run using tests/Support/isolated_postgres.py only.
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false, 'sms.send.bill_issued' => false, 'mpesa.c2b.auto_record' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $customerSequence = 0;
    $this->customer = function () use (&$customerSequence): Customer {
        $customerSequence++;

        return Customer::query()->create(['customer_number' => 'DISC-MONEY-'.$customerSequence, 'name' => 'Synthetic Money '.$customerSequence, 'phone' => '0712345678', 'status' => 'ACTIVE']);
    };
    $this->pay = fn (Customer $customer, string $amount, string $method = 'CASH', ?string $reference = null, bool $shared = false) => app(PaymentService::class)
        ->recordAndAllocate($customer, null, $amount, $method, now(), $this->admin, $reference, allowRepeatedReference: $shared);
    $this->statement = function (string $code, string $amount, ?Customer $customer = null) {
        $csv = "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n"
            .$code.',19/11/2026 10:00:00,Pay Bill,Completed,'.$amount.',,2547****678 - SYNTHETIC,'.($customer?->customer_number ?? '8104670')."\n";

        return app(MpesaPayments::class)->stageStatement(UploadedFile::fake()->createWithContent('synthetic.csv', $csv), $this->admin);
    };
    $this->rejects = function (callable $action): bool {
        try {
            $action();

            return false;
        } catch (ValidationException) {
            return true;
        }
    };
    $this->evidence = function (string $scenario, array $state): void {
        fwrite(STDOUT, '\nDISCOVERY_MONEY '.json_encode(['scenario' => $scenario] + $state)."\n");
    };
});

it('discovery: refuses a backdated deposit that makes an intermediate refund day negative', function () {
    $a = ($this->customer)();
    $b = ($this->customer)();
    $this->travelTo(Carbon::parse('2026-11-16 10:00:00', 'Africa/Nairobi'));
    ($this->pay)($a, '1000.00');
    $this->travelTo(Carbon::parse('2026-11-17 10:00:00', 'Africa/Nairobi'));
    app(AccountSettlementService::class)->refundCredit($a, '900.00', 'cash', 'DISC-REFUND-1', 'Customer moved away', $this->admin);
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00', 'Africa/Nairobi'));
    ($this->pay)($b, '1000.00');
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    $rejected = ($this->rejects)(fn () => app(CashDepositService::class)->record(Carbon::parse('2026-11-16'), '500.00', 'DISC-BANK-1', $this->admin));
    $middle = app(CashUp::class)->day(Carbon::parse('2026-11-17'))['cashOnHand'];
    ($this->evidence)('backdate_refund_trough', ['rejected' => $rejected, 'intermediate_cash' => $middle]);
    expect($rejected)->toBeTrue()->and($middle)->toBe('100.00');
});

it('discovery: refuses a backdated deposit that makes an intermediate reversal day negative', function () {
    $a = ($this->customer)();
    $b = ($this->customer)();
    $this->travelTo(Carbon::parse('2026-11-16 10:00:00', 'Africa/Nairobi'));
    $first = ($this->pay)($a, '1000.00');
    $this->travelTo(Carbon::parse('2026-11-17 10:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($first, $this->admin, 'Customer receipt was entered twice');
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00', 'Africa/Nairobi'));
    ($this->pay)($b, '1000.00');
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    $rejected = ($this->rejects)(fn () => app(CashDepositService::class)->record(Carbon::parse('2026-11-16'), '500.00', 'DISC-BANK-2', $this->admin));
    $middle = app(CashUp::class)->day(Carbon::parse('2026-11-17'))['cashOnHand'];
    ($this->evidence)('backdate_reversal_trough', ['rejected' => $rejected, 'intermediate_cash' => $middle]);
    expect($rejected)->toBeTrue()->and($middle)->toBe('0.00');
});

it('discovery: preserves total collected and live customer credit after two transfers and a reversal', function () {
    [$a, $b, $c] = [($this->customer)(), ($this->customer)(), ($this->customer)()];
    $this->travelTo(Carbon::parse('2026-11-16 10:00:00', 'Africa/Nairobi'));
    $first = ($this->pay)($a, '725.49');
    $this->travelTo(Carbon::parse('2026-11-17 10:00:00', 'Africa/Nairobi'));
    $second = app(PaymentReversalService::class)->transfer($first, $b, $this->admin, 'Wrong neighbour was selected');
    $this->travelTo(Carbon::parse('2026-11-18 10:00:00', 'Africa/Nairobi'));
    $third = app(PaymentReversalService::class)->transfer($second, $c, $this->admin, 'Correct household identified');
    $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($third, $this->admin, 'Bank confirmed no money was received');
    expect(app(AccountService::class)->accountBalance($a))->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($b))->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($c))->toBe('0.00')
        ->and(app(CashUp::class)->day(now())['cashOnHand'])->toBe('0.00')
        ->and(app(CashUp::class)->day(Carbon::parse('2026-11-16'))['received'])->toBe('725.49')
        ->and(app(CashUp::class)->day(now())['total'])->toBe('-725.49');
});

it('discovery: full credit refund returns its original result on an identical lost-response retry', function () {
    $customer = ($this->customer)();
    ($this->pay)($customer, '1000.00');
    $service = app(AccountSettlementService::class);
    $first = $service->refundCredit($customer, '1000.00', 'cash', 'DISC-FULL-REFUND', 'Customer moved away', $this->admin, 'discovery-full-refund');
    $second = $service->refundCredit($customer, '1000.00', 'cash', 'DISC-FULL-REFUND', 'Customer moved away', $this->admin, 'discovery-full-refund');
    expect($second->id)->toBe($first->id)->and(AccountAdjustment::query()->where('category', 'REFUND')->count())->toBe(1);
});

it('discovery: a partial write-off replay after midnight retains its original business date', function () {
    $customer = ($this->customer)();
    app(AccountAdjustmentService::class)->record($customer, 'OPENING_BALANCE', '1000.00', now(), $this->admin, 'Verified synthetic opening debt');
    $service = app(AccountSettlementService::class);
    $first = $service->writeOff($customer, '100.00', 'Verified irrecoverable disputed amount', $this->admin, 'discovery-midnight-writeoff');
    $this->travelTo(Carbon::parse('2026-11-21 00:01:00', 'Africa/Nairobi'));
    $second = $service->writeOff($customer, '100.00', 'Verified irrecoverable disputed amount', $this->admin, 'discovery-midnight-writeoff');
    expect($second->id)->toBe($first->id)->and(AccountAdjustment::query()->where('category', 'WRITE_OFF')->count())->toBe(1);
});

it('discovery: changing a refund payout method under one adjustment key rejects a payload conflict', function () {
    $customer = ($this->customer)();
    $adjust = app(AccountAdjustmentService::class);
    $adjust->record($customer, 'DEBIT_ADJUSTMENT', '100.00', now(), $this->admin, 'Synthetic customer refund', operationKey: 'discovery-method-conflict', category: 'REFUND', refundMethod: 'CASH');
    $rejected = ($this->rejects)(fn () => $adjust->record($customer, 'DEBIT_ADJUSTMENT', '100.00', now(), $this->admin, 'Synthetic customer refund', operationKey: 'discovery-method-conflict', category: 'REFUND', refundMethod: 'BANK'));
    ($this->evidence)('refund_method_conflict', ['rejected' => $rejected, 'stored_method' => AccountAdjustment::query()->sole()->refund_method]);
    expect($rejected)->toBeTrue();
});

it('discovery: later statement evidence with a changed receipt amount is quarantined for review', function () {
    $customer = ($this->customer)();
    ($this->statement)('DM00000001', '100.00', $customer);
    $transaction = MpesaTransaction::query()->sole();
    app(MpesaPayments::class)->assign($transaction, $customer, $this->admin);
    $import = ($this->statement)('DM00000001', '1000.00', $customer);
    $stored = MpesaTransaction::query()->sole();
    ($this->evidence)('statement_amount_changed', ['status' => $stored->status, 'stored_amount' => $stored->amount, 'second_import_summary' => $import->summary, 'live_payments' => MpesaPayments::liveTotal('DM00000001')]);
    expect($stored->status)->toBe(MpesaTransaction::NEEDS_REVIEW);
});

it('discovery: a conflicting C2B repeat cannot silently retain the old receipt amount', function () {
    $customer = ($this->customer)();
    $payload = ['TransID' => 'DM00000002', 'TransAmount' => '100.00', 'TransTime' => '20261119100000', 'BillRefNumber' => $customer->customer_number, 'FirstName' => 'SYNTHETIC'];
    $service = app(MpesaPayments::class);
    $first = $service->receiveNotification($payload);
    $service->assign($first, $customer, $this->admin);
    $conflict = $service->receiveNotification(array_replace($payload, ['TransAmount' => '1000.00']));
    ($this->evidence)('notification_amount_changed', ['status' => $conflict->status, 'stored_amount' => $conflict->amount]);
    expect($conflict->status)->toBe(MpesaTransaction::NEEDS_REVIEW);
});

it('discovery: an already reconciled receipt cannot create further customer credit through a confirmed manual split', function () {
    [$a, $b, $c] = [($this->customer)(), ($this->customer)(), ($this->customer)()];
    ($this->statement)('DM00000003', '1000.00');
    $service = app(MpesaPayments::class);
    $service->split(MpesaTransaction::query()->sole(), [['customer' => $a, 'amount' => '400.00'], ['customer' => $b, 'amount' => '600.00']], $this->admin);
    $rejected = ($this->rejects)(fn () => ($this->pay)($c, '500.00', 'MPESA', 'DM00000003', true));
    ($this->evidence)('known_receipt_overcredited', ['rejected' => $rejected, 'receipt_amount' => MpesaTransaction::query()->sole()->amount, 'live_payments' => MpesaPayments::liveTotal('DM00000003')]);
    expect($rejected)->toBeTrue()->and(MpesaPayments::liveTotal('DM00000003'))->toBe('1000.00');
});

it('discovery: stale ignored intent cannot overwrite an already assigned receipt', function () {
    $customer = ($this->customer)();
    ($this->statement)('DM00000004', '500.00');
    $stale = MpesaTransaction::query()->sole();
    $assigned = MpesaTransaction::query()->sole();
    $service = app(MpesaPayments::class);
    $service->assign($assigned, $customer, $this->admin);
    $rejected = ($this->rejects)(fn () => $service->ignore($stale, $this->admin, 'Stale second operator decision'));
    ($this->evidence)('stale_ignore_after_assign', ['rejected' => $rejected, 'status' => $stale->fresh()->status, 'payment_count' => Payment::query()->count()]);
    expect($rejected)->toBeTrue()->and($stale->fresh()->status)->toBe(MpesaTransaction::RECORDED);
});

it('discovery: splitting then transferring one share and reversing the other conserves the whole receipt', function () {
    [$a, $b, $c] = [($this->customer)(), ($this->customer)(), ($this->customer)()];
    ($this->statement)('DM00000005', '1000.00');
    $service = app(MpesaPayments::class);
    $service->split(MpesaTransaction::query()->sole(), [['customer' => $a, 'amount' => '333.33'], ['customer' => $b, 'amount' => '666.67']], $this->admin);
    $first = Payment::query()->where('customer_id', $a->id)->sole();
    $second = Payment::query()->where('customer_id', $b->id)->sole();
    app(PaymentReversalService::class)->transfer($first, $c, $this->admin, 'Correct split recipient identified');
    app(PaymentReversalService::class)->reverse($second, $this->admin, 'Whole split entered on wrong accounts');
    expect(MpesaPayments::liveTotal('DM00000005'))->toBe('0.00')
        ->and(MpesaTransaction::query()->sole()->status)->toBe(MpesaTransaction::NEEDS_REVIEW)
        ->and(app(AccountService::class)->accountBalance($a))->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($b))->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($c))->toBe('0.00');
});

it('discovery: a bank reference matching an M-Pesa code cannot reconcile a different payment rail', function () {
    $customer = ($this->customer)();
    ($this->pay)($customer, '500.00', 'BANK', 'DM00000006');
    ($this->statement)('DM00000006', '500.00');
    $transaction = MpesaTransaction::query()->sole();
    ($this->evidence)('cross_rail_reference_collision', ['status' => $transaction->status, 'live_mpesa_payments' => Payment::query()->where('method', 'MPESA')->count(), 'reported_live_total' => MpesaPayments::liveTotal('DM00000006')]);
    expect($transaction->status)->not->toBe(MpesaTransaction::ALREADY_RECORDED);
});

it('discovery: identical bank-deposit retries do not book the same deposit twice', function () {
    $customer = ($this->customer)();
    ($this->pay)($customer, '2000.00');
    $service = app(CashDepositService::class);
    $service->record(now(), '500.00', 'DISC-BANK-RETRY', $this->admin);
    $rejected = ($this->rejects)(fn () => $service->record(now(), '500.00', 'DISC-BANK-RETRY', $this->admin));
    ($this->evidence)('deposit_lost_response_retry', ['rejected' => $rejected, 'deposits' => DB::table('cash_deposits')->count(), 'cash_on_hand' => app(CashUp::class)->day(now())['cashOnHand']]);
    expect(DB::table('cash_deposits')->count())->toBe(1);
});

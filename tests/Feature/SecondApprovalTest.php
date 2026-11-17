<?php

use App\Models\ApprovalRequest;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\ApprovalService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Support\AdminNavigation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.approval_threshold' => '5000.00', 'sms.send.payment_received' => false]);
    $this->asker = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Asker']);
    $this->approver = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Approver']);
    $this->actingAs($this->asker);
    $this->customer = Customer::create(['customer_number' => 'APR-1', 'name' => 'Approval Customer', 'status' => 'ACTIVE']);
    $this->owe = fn (string $amount) => app(AccountAdjustmentService::class)->record($this->customer, 'OPENING_BALANCE', $amount, CarbonImmutable::parse('2026-10-01'), $this->asker, 'Opening balance');
    $this->balance = fn () => app(AccountService::class)->accountBalance($this->customer->fresh());
});

it('sends a large write-off to the other administrator, who carries it out by approving it', function () {
    ($this->owe)('8000.00');

    Livewire::test('admin.customers.account-settlement', ['customerId' => $this->customer->id])
        ->call('open', 'writeoff')
        ->set('amount', '8,000')->set('reason', 'Customer died, estate has no assets')->set('confirmed', true)
        ->call('save')->assertHasNoErrors();

    expect(($this->balance)())->toBe('8000.00');
    $request = ApprovalRequest::query()->sole();
    expect($request->status)->toBe('PENDING')->and($request->kind)->toBe('WRITE_OFF');

    // The one who asked cannot approve it.
    expect(fn () => app(ApprovalService::class)->approve($request, $this->asker))->toThrow(ValidationException::class);

    $this->actingAs($this->approver);
    Livewire::test('admin.approvals.approvals')->assertSee('Approval Customer')->assertSee('Approve')
        ->call('confirmApprove', $request->id)->call('approve')->assertHasNoErrors();

    expect($request->fresh()->status)->toBe('APPROVED')
        ->and($request->fresh()->decided_by)->toBe($this->approver->id)
        ->and(($this->balance)())->toBe('0.00');
});

it('lets small amounts and a lone administrator through at once', function () {
    ($this->owe)('9000.00');
    Livewire::test('admin.customers.account-settlement', ['customerId' => $this->customer->id])
        ->call('open', 'writeoff')->set('amount', '1000')->set('reason', 'Goodwill after the burst main')->set('confirmed', true)
        ->call('save')->assertHasNoErrors();
    expect(($this->balance)())->toBe('8000.00')->and(ApprovalRequest::query()->count())->toBe(0);

    $this->approver->update(['active' => false]);
    Livewire::test('admin.customers.account-settlement', ['customerId' => $this->customer->id])
        ->call('open', 'writeoff')->set('amount', '8000')->set('reason', 'Customer died, estate has no assets')->set('confirmed', true)
        ->call('save')->assertHasNoErrors();
    expect(($this->balance)())->toBe('0.00')->and(ApprovalRequest::query()->count())->toBe(0);
});

it('refuses a write-off larger than the debt when asked, not when approved', function () {
    ($this->owe)('6000.00');
    expect(fn () => app(ApprovalService::class)->request('WRITE_OFF', $this->customer, '7000.00', 'More than they owe here', $this->asker))
        ->toThrow(ValidationException::class);
});

it('sends a large payment reversal for approval, and marks it failed if it can no longer be done', function () {
    ($this->owe)('6000.00');
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '6000.00', 'MPESA', CarbonImmutable::parse('2026-10-10 09:00', 'UTC'), $this->asker, 'QK99AB34CD');

    Livewire::test('admin.billing.account-payments', ['customerId' => $this->customer->id])
        ->call('start', $payment->id, 'reverse')->set('reason', 'Bounced at the bank')->call('save')->assertHasNoErrors();
    $request = ApprovalRequest::query()->sole();
    expect($request->kind)->toBe('REVERSAL')->and($request->payment_id)->toBe($payment->id)
        ->and(Payment::query()->find($payment->id)->reversed_at)->toBeNull();

    // A second request for the same payment is refused.
    expect(fn () => app(ApprovalService::class)->request('REVERSAL', $this->customer, '6000.00', 'Bounced again', $this->asker, [], $payment))
        ->toThrow(ValidationException::class);

    // Reversed meanwhile some other way: approving reports why it could not be done.
    app(PaymentReversalService::class)->reverse($payment, $this->approver, 'Reversed directly');
    $done = app(ApprovalService::class)->approve($request, $this->approver);
    expect($done->status)->toBe('FAILED')->and($done->result)->toContain('Could not be done');
});

it('approves a reversal and lets the other administrator refuse or the asker withdraw', function () {
    ($this->owe)('6000.00');
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '6000.00', 'MPESA', CarbonImmutable::parse('2026-10-10 09:00', 'UTC'), $this->asker, 'QK88AB34CD');
    $service = app(ApprovalService::class);

    $refused = $service->request('REVERSAL', $this->customer, '6000.00', 'Bounced at the bank', $this->asker, [], $payment);
    expect(fn () => $service->reject($refused, $this->approver, ''))->toThrow(ValidationException::class);
    expect($service->reject($refused, $this->approver, 'The bank confirmed it cleared')->status)->toBe('REJECTED');

    $withdrawn = $service->request('REVERSAL', $this->customer, '6000.00', 'Bounced at the bank', $this->asker, [], $payment);
    expect($service->reject($withdrawn, $this->asker, '')->status)->toBe('CANCELLED');

    $approved = $service->approve($service->request('REVERSAL', $this->customer, '6000.00', 'Bounced at the bank', $this->asker, [], $payment), $this->approver);
    expect($approved->status)->toBe('APPROVED')->and(Payment::query()->find($payment->id)->reversed_at)->not->toBeNull()
        ->and(($this->balance)())->toBe('6000.00');
});

it('shows the waiting count beside Approvals in the menu', function () {
    ($this->owe)('6000.00');
    app(ApprovalService::class)->request('WRITE_OFF', $this->customer, '6000.00', 'Customer died, estate has no assets', $this->asker);
    expect(AdminNavigation::badges()['admin.approvals.index'] ?? 0)->toBe(1);
});

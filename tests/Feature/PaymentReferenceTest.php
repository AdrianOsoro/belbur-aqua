<?php

use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'REF-1', 'name' => 'Reference One', 'status' => 'ACTIVE']);
    $this->other = Customer::create(['customer_number' => 'REF-2', 'name' => 'Reference Two', 'status' => 'ACTIVE']);
    $this->pay = fn (string $method, ?string $reference, ?Customer $customer = null, bool $repeat = false) => app(PaymentService::class)
        ->recordAndAllocate($customer ?? $this->customer, null, '100.00', $method, now(), $this->admin, $reference, allowRepeatedReference: $repeat);
});

it('requires a valid M-Pesa code and stores it upper case without spaces', function () {
    expect(fn () => ($this->pay)('MPESA', null))->toThrow(ValidationException::class, 'M-Pesa confirmation code')
        ->and(fn () => ($this->pay)('MPESA', 'M-PESA'))->toThrow(ValidationException::class, '10 letters and digits')
        ->and(($this->pay)('MPESA', ' qk12 ab34cd ')->transaction_reference)->toBe('QK12AB34CD');
});

it('never records the same M-Pesa code twice, even for another customer or with confirmation', function () {
    ($this->pay)('MPESA', 'QK12AB34CD');

    expect(fn () => ($this->pay)('MPESA', 'qk12ab34cd', $this->other, repeat: true))
        ->toThrow(ValidationException::class, 'already recorded')
        ->and(Payment::count())->toBe(1);
});

it('requires a bank reference, and asks before repeating any other reference', function () {
    expect(fn () => ($this->pay)('BANK', '  '))->toThrow(ValidationException::class, 'bank reference');

    ($this->pay)('CASH', 'Receipt 0042');
    expect(fn () => ($this->pay)('CASH', 'RECEIPT 0042'))->toThrow(ValidationException::class, 'already used');
    ($this->pay)('CASH', 'RECEIPT 0042', repeat: true);
    ($this->pay)('CASH', null); // cash without a receipt number is fine

    expect(Payment::count())->toBe(3);
});

it('warns on the payment screen as soon as a used reference is entered', function () {
    ($this->pay)('MPESA', 'QK12AB34CD');
    ($this->pay)('CASH', 'RCPT-77');
    $this->actingAs($this->admin);

    $page = Livewire::test('admin.payments.record-payment')->call('selectCustomer', $this->other->id)
        ->set('amount', '50')->set('transactionReference', 'qk12ab34cd')
        ->assertSee('This reference is already recorded')->assertDontSee('This is a different payment with the same reference')
        ->call('review')->assertHasErrors(['transactionReference']);

    $page->set('method', 'CASH')->set('transactionReference', 'RCPT-77')
        ->assertSee('This is a different payment with the same reference')
        ->call('review')->assertHasErrors(['transactionReference'])
        ->set('differentPayment', true)->call('review')->assertHasNoErrors()
        ->call('recordPayment')->assertHasNoErrors();

    expect(Payment::query()->where('transaction_reference', 'RCPT-77')->count())->toBe(2);
});

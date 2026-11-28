<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-20 10:00:00'));
    config(['billing.business.mpesa_paybill' => '123456', 'billing.business.mpesa_account' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Cashier One']);
    $tariff = TariffSchedule::create(['name' => 'Docs', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['customer_number' => 'CUS-DOCS0001', 'name' => 'Amina Wanjiku', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CON-DOCS', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'North']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-DOCS', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $this->bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '110', $this->admin);
});

it('prints a bill with readings, charges, amount due, account balance and payment instructions', function () {
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '200.00', 'MPESA', now(), $this->admin, 'QX1B3C4D5E');

    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', $this->bill))
        ->assertOk()
        ->assertSeeInOrder(['Water bill', $this->bill->bill_number, 'Amina Wanjiku', 'M-DOCS'])
        ->assertSeeInOrder(['Previous reading', '100', 'Current reading', '110', 'Water used', '10'])
        ->assertSeeInOrder(['Bill total', 'KES 600.00', 'Paid towards this bill', 'KES 200.00', 'Amount due on this bill', 'KES 400.00'])
        ->assertSee('KES 400.00 owed')
        // Without a shared collection account, the customer number is the account.
        ->assertSee('Paybill <strong>123456</strong>, Account <strong>CUS-DOCS0001</strong>', false);
});

it('prints a receipt showing what the payment settled and any credit left', function () {
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '700.00', 'MPESA', now(), $this->admin, 'QX2B3C4D5E');

    $this->actingAs($this->admin)->get(route('admin.payments.receipt', $payment))
        ->assertOk()
        ->assertSeeInOrder(['Payment receipt', $payment->payment_number, 'Amina Wanjiku', 'M-Pesa', 'QX2', 'Cashier One'])
        ->assertSeeInOrder(['Water bill '.$this->bill->bill_number, 'KES 600.00', 'Held as account credit', 'KES 100.00', 'Amount received', 'KES 700.00'])
        ->assertSee('KES 100.00 credit');
});

it('prints the receipt on 80 mm receipt paper when asked, and remembers that size', function () {
    $payment = app(PaymentService::class)->recordAndAllocate($this->customer, null, '700.00', 'MPESA', now(), $this->admin, 'QX2B3C4D5E');

    $small = $this->actingAs($this->admin)->get(route('admin.payments.receipt', [$payment, 'size' => 'small']))
        ->assertOk()
        ->assertSee('size: 80mm auto', false)
        ->assertSeeInOrder(['Payment receipt', $payment->payment_number, 'CUS-DOCS0001', 'Amina Wanjiku', 'M-Pesa', 'QX2B3C4D5E'])
        ->assertSeeInOrder(['Water bill '.$this->bill->bill_number, 'KES 600.00', 'Held as account credit', 'KES 100.00', 'Amount', 'KES 700.00', 'KES 100.00 credit', 'Cashier One'])
        ->assertCookie('receipt_size', 'small');

    // The next receipt opens on the remembered size; A4 can be chosen again on the page.
    $this->withCookie('receipt_size', 'small')->get(route('admin.payments.receipt', $payment))->assertOk()->assertSee('size: 80mm auto', false);
    $this->withCookie('receipt_size', 'small')->get(route('admin.payments.receipt', [$payment, 'size' => 'a4']))
        ->assertOk()->assertSee('Amount received')->assertDontSee('size: 80mm auto', false)->assertCookie('receipt_size', 'a4');
    // Anything else falls back to A4.
    $this->withCookie('receipt_size', 'huge')->get(route('admin.payments.receipt', [$payment, 'size' => 'tiny']))->assertOk()->assertSee('Amount received');
});

it('keeps printed documents for administrators only', function () {
    $payment = Payment::query()->create([
        'payment_number' => 'PAY-DOCS', 'customer_id' => $this->customer->id, 'amount' => '1.00', 'method' => 'CASH',
        'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    $this->actingAs($agent)->get(route('admin.billing.bills.print', $this->bill))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.payments.receipt', $payment))->assertForbidden();
    $this->actingAs($agent)->get(route('admin.customers.statement.print', $this->customer))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', Bill::max('id') + 1))->assertNotFound();
});

it('offers the receipt right after recording a payment', function () {
    $this->actingAs($this->admin);

    $component = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')
        ->call('selectCustomer', $this->customer->id)
        ->set('amount', '50.00')
        ->call('recordPayment')
        ->assertHasNoErrors()
        ->assertSee('Print receipt');

    expect($component->get('receiptPaymentId'))->toBe(Payment::sole()->id);
});

it('prints the account statement with a running balance', function () {
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '250.00', 'CASH', now(), $this->admin);

    $this->actingAs($this->admin)->get(route('admin.customers.statement.print', $this->customer))
        ->assertOk()
        ->assertSeeInOrder(['Account statement', 'CUS-DOCS0001', 'Amina Wanjiku', 'KES 350.00', 'owed'])
        ->assertSeeInOrder(['Water bill', 'KES 600.00', 'Payment', 'KES 250.00', 'KES 350.00']);

    Livewire::test('admin.billing.account-statement', ['customerId' => $this->customer->id])
        ->assertSee('Print statement')->assertSee('Water bill')->assertSee('KES 350.00');
});

it('heads the printed bill with the total to pay, as the bill text does, including an imported balance', function () {
    AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1000.00',
        'adjustment_date' => '2026-09-01', 'reason' => 'Opening', 'reference' => 'CUTOVER-CUS-DOCS0001', 'created_by' => $this->admin->id]);

    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', $this->bill))
        ->assertOk()
        ->assertSeeInOrder(['Total to pay', 'KES 1,600.00', 'This bill KES 600.00 + earlier balance KES 1,000.00', 'Pay by', '4 Nov 2026']);
});

it('says there is nothing to pay on a bill covered by credit, with no date to pay by', function () {
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '900.00', 'MPESA', now(), $this->admin, 'QX9B3C4D5E');

    $this->actingAs($this->admin)->get(route('admin.billing.bills.print', $this->bill))
        ->assertOk()
        ->assertSeeInOrder(['Total to pay', 'KES 0.00', 'Nothing to pay: covered by your credit', 'Pay by', 'Nothing to pay']);
});

it('numbers receipts R- and five digits, and prints an imported balance as balance brought forward', function () {
    AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '1000.00',
        'adjustment_date' => '2026-09-01', 'reason' => 'Opening', 'reference' => 'CUTOVER-CUS-DOCS0001', 'created_by' => $this->admin->id]);
    $payments = app(PaymentService::class);
    $first = $payments->recordAndAllocate($this->customer, null, '300.00', 'CASH', now(), $this->admin);
    $second = $payments->recordAndAllocate($this->customer, null, '200.00', 'CASH', now(), $this->admin);

    expect($first->payment_number)->toMatch('/^R-\d{5}$/')
        ->and((int) substr($second->payment_number, 2))->toBe((int) substr($first->payment_number, 2) + 1);

    foreach (['a4', 'small'] as $size) {
        $this->actingAs($this->admin)->get(route('admin.payments.receipt', ['payment' => $first, 'size' => $size]))
            ->assertOk()->assertSee($first->payment_number)
            ->assertSee('Balance brought forward (1 Sep 2026)')->assertDontSee('CUTOVER-');
    }
    $this->actingAs($this->admin)->get(route('admin.customers.statement.print', $this->customer))
        ->assertOk()->assertSee('Balance brought forward')->assertDontSee('CUTOVER-');
});

<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\ServiceFeePayment;
use App\Models\User;
use App\Services\ServiceFeeService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-12 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $customer = Customer::create([
        'customer_number' => 'SFI-'.Str::random(16), 'name' => 'UI idempotency customer', 'status' => 'ACTIVE',
    ]);
    $this->connection = Connection::create([
        'connection_number' => 'SFI-'.Str::random(16), 'customer_id' => $customer->id, 'status' => 'ACTIVE',
    ]);
    $this->fee = ServiceFee::create([
        'connection_id' => $this->connection->id, 'standard_fee' => '0.30', 'piping_fee' => '0.00',
        'assessed_at' => '2026-10-12', 'created_by' => $this->admin->id,
    ]);
});

it('retains the UUID through selection form resets and fee creation and rotates only after payment success', function () {
    $ui = Livewire::test('admin.service-management.new-service-fees');
    $key = $ui->get('operationKey');
    expect(Str::isUuid($key))->toBeTrue();
    $ui->call('selectConnection', $this->connection->id)->set('paymentAmount', '0.10')
        ->call('clearSelection')->assertSet('operationKey', $key)->assertSet('paymentAmount', '');
    $unassessed = Connection::create([
        'connection_number' => 'SFI-'.Str::random(16), 'customer_id' => $this->connection->customer_id, 'status' => 'ACTIVE',
    ]);
    $ui->call('selectConnection', $unassessed->id)->set('standardFee', '1.00')->call('createServiceFee')
        ->assertHasNoErrors()->assertSet('operationKey', $key);
    $ui->call('selectConnection', $this->connection->id)->set('paymentAmount', '0.10')->call('recordPayment')
        ->assertHasNoErrors()->assertSet('paymentAmount', '')
        ->assertSet('successMessage', 'New Service Fee payment recorded successfully.');
    $secondKey = $ui->get('operationKey');
    expect(Str::isUuid($secondKey))->toBeTrue()->and($secondKey)->not->toBe($key)
        ->and(ServiceFeePayment::where('operation_key', $key)->count())->toBe(1);
    $ui->set('paymentAmount', '0.20')->call('recordPayment')->assertHasNoErrors()->assertViewHas('status', 'PAID');
    expect($ui->get('operationKey'))->not->toBe($secondKey)
        ->and(ServiceFeePayment::where('operation_key', $secondKey)->count())->toBe(1)
        ->and($this->fee->payments()->count())->toBe(2);
});

it('keeps the key and form values after client validation failures', function (string $field, mixed $value) {
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id)
        ->set('paymentAmount', '0.10');
    $key = $ui->get('operationKey');
    $ui->set($field, $value)->call('recordPayment')->assertHasErrors($field)
        ->assertSet('operationKey', $key)->assertSet($field, $value)->assertSet('successMessage', null);
    expect(ServiceFeePayment::count())->toBe(0);
})->with([
    ['selectedConnectionId', null], ['paymentAmount', '0'], ['paymentDate', 'bad'],
    ['paymentMethod', 'CHEQUE'], ['transactionReference', str_repeat('a', 256)],
    ['paymentNotes', str_repeat('a', 2001)],
]);

it('maps decimal and balance service errors to the payment field and keeps the key for a corrected retry', function (string $amount) {
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id);
    $key = $ui->get('operationKey');
    $ui->set('paymentAmount', $amount)->call('recordPayment')->assertHasErrors('paymentAmount')
        ->assertHasNoErrors('amount')->assertSet('operationKey', $key)->assertSet('paymentAmount', $amount);
    expect(ServiceFeePayment::count())->toBe(0);
    $ui->set('paymentAmount', '0.30')->call('recordPayment')->assertHasNoErrors();
    expect($ui->get('operationKey'))->not->toBe($key)
        ->and(ServiceFeePayment::where('operation_key', $key)->count())->toBe(1);
})->with(['1e-1', '0.004', '0.31', '9999999999.995']);

it('shows payload conflicts without rotating the key and can replay the original payload', function () {
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id);
    $key = $ui->get('operationKey');
    app(ServiceFeeService::class)->recordPayment(
        $this->fee, '0.10', Carbon::parse($ui->get('paymentDate')), 'MPESA', $this->admin, operationKey: $key,
    );
    $ui->set('paymentAmount', '0.20')->call('recordPayment')->assertHasErrors('paymentAmount')
        ->assertSee('This operation key was already used for a different request. Reload the form and try again.')
        ->assertSet('operationKey', $key);
    $ui->set('paymentAmount', '0.100')->call('recordPayment')->assertHasNoErrors();
    expect($ui->get('operationKey'))->not->toBe($key)->and($this->fee->payments()->count())->toBe(1);
});

it('hides database and unexpected errors while retaining the retry key and input', function (string $failure) {
    $exception = $failure === 'database'
        ? new QueryException('pgsql', 'secret database query', [], new Exception('private failure detail'))
        : new RuntimeException('private failure detail');
    $this->partialMock(ServiceFeeService::class, function ($mock) use ($exception) {
        $mock->shouldReceive('recordPayment')->once()->andThrow($exception);
    });
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id);
    $key = $ui->get('operationKey');
    $ui->set('paymentAmount', '0.10')->set('transactionReference', 'REF')->set('paymentNotes', 'Notes')
        ->call('recordPayment')->assertHasErrors('paymentAmount')
        ->assertSee('Unable to record service fee payment. Please try again.')
        ->assertDontSee('private failure detail')->assertDontSee('secret database query')
        ->assertSet('operationKey', $key)->assertSet('paymentAmount', '0.10')
        ->assertSet('transactionReference', 'REF')->assertSet('paymentNotes', 'Notes')->assertSet('successMessage', null);
    expect(ServiceFeePayment::count())->toBe(0);
})->with(['database', 'unexpected']);

it('recovers a committed payment after a lost response even though the fee is now fully paid', function () {
    $service = new ServiceFeeService;
    $loseResponse = true;
    $this->partialMock(ServiceFeeService::class, function ($mock) use ($service, &$loseResponse) {
        $mock->shouldReceive('recordPayment')->twice()->andReturnUsing(function (...$arguments) use ($service, &$loseResponse) {
            $payment = $service->recordPayment(...$arguments);
            if ($loseResponse) {
                $loseResponse = false;
                throw new RuntimeException('Simulated response loss after commit.');
            }

            return $payment;
        });
    });
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $this->connection->id);
    $key = $ui->get('operationKey');
    $ui->set('paymentAmount', '0.30')->call('recordPayment')->assertHasErrors('paymentAmount')
        ->assertSet('operationKey', $key)->assertSet('paymentAmount', '0.30')->assertViewHas('status', 'PAID')
        ->assertSee('Unable to record service fee payment. Please try again.')->assertSee('Record Payment')
        ->assertDontSee('Simulated response loss after commit.');
    expect($this->fee->payments()->count())->toBe(1);
    $ui->call('recordPayment')->assertHasNoErrors()->assertSet('paymentAmount', '')
        ->assertSet('successMessage', 'New Service Fee payment recorded successfully.');
    expect($ui->get('operationKey'))->not->toBe($key)
        ->and(ServiceFeePayment::where('operation_key', $key)->count())->toBe(1);
});

it('locks the service fee payment operation key against browser changes', function () {
    Livewire::test('admin.service-management.new-service-fees')->set('operationKey', 'tampered');
})->throws(CannotUpdateLockedPropertyException::class);

<?php

use App\Models\Customer;
use App\Models\User;
use App\Mpesa\AccountMatcher;
use App\Support\CustomerNumber;
use App\Support\PaymentInstructions;
use Livewire\Livewire;

it('adds a check digit that catches every single wrong digit and every swap of neighbouring digits', function () {
    // Damm's published example: 572 gets check digit 4.
    expect(CustomerNumber::withCheckDigit('572'))->toBe('5724')
        ->and(CustomerNumber::isValid('5724'))->toBeTrue();

    foreach (range(1000, 1999) as $base) {
        $number = CustomerNumber::withCheckDigit((string) $base);
        expect(CustomerNumber::isValid($number))->toBeTrue();
        for ($at = 0; $at < strlen($number); $at++) {
            foreach (range(0, 9) as $digit) {
                if ((string) $digit !== $number[$at]) {
                    expect(CustomerNumber::isValid(substr_replace($number, (string) $digit, $at, 1)))->toBeFalse();
                }
            }
            if ($at + 1 < strlen($number) && $number[$at] !== $number[$at + 1]) {
                $swapped = $number;
                [$swapped[$at], $swapped[$at + 1]] = [$number[$at + 1], $number[$at]];
                expect(CustomerNumber::isValid($swapped))->toBeFalse();
            }
        }
    }

    expect(CustomerNumber::isValid('CUS-TUK7VJQC'))->toBeFalse()
        ->and(CustomerNumber::isValid(null))->toBeFalse();
});

it('gives each new customer the next five-digit number', function () {
    $first = Customer::create(['name' => 'Jane Wanjiru', 'status' => 'ACTIVE']);
    $second = Customer::create(['name' => 'Peter Kiprop', 'status' => 'ACTIVE']);

    expect($first->customer_number)->toMatch('/^\d{5}$/')
        ->and(CustomerNumber::isValid($first->customer_number))->toBeTrue()
        ->and((int) substr($second->customer_number, 0, 4))->toBe((int) substr($first->customer_number, 0, 4) + 1);
});

it('keeps a customer number given explicitly', function () {
    expect(Customer::create(['customer_number' => 'CUS-0042', 'name' => 'Kept', 'status' => 'ACTIVE'])->customer_number)->toBe('CUS-0042');
});

it('matches the number as customers type it, the old CUS- number too, and never a mistyped one', function () {
    config(['billing.business.mpesa_account' => '8104670', 'billing.business.mpesa_account_reference' => true]);
    $customer = Customer::create(['name' => 'Mary Muigai', 'status' => 'ACTIVE']);
    $customer->forceFill(['previous_customer_number' => 'CUS-TUK7VJQC'])->save();
    $number = $customer->customer_number;

    expect(PaymentInstructions::account($customer))->toBe('8104670#'.$number);

    $matcher = new AccountMatcher;
    expect($matcher->customerId('8104670#'.$number))->toBe($customer->id)
        ->and($matcher->customerId($number))->toBe($customer->id)
        ->and($matcher->customerId(substr($number, 0, 3).' '.substr($number, 3)))->toBe($customer->id)
        ->and($matcher->customerId('8104670#CUSTUK7VJQC'))->toBe($customer->id);

    // One digit wrong: no customer has that number, so the payment waits for the office.
    $typo = substr_replace($number, (string) (((int) $number[2] + 1) % 10), 2, 1);
    expect((new AccountMatcher)->customerId('8104670#'.$typo))->toBeNull();
});

it('finds a customer on the customers screen by the CUS- number they had before', function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
    $customer = Customer::create(['name' => 'Rose Momanyi', 'status' => 'ACTIVE']);
    $customer->forceFill(['previous_customer_number' => 'CUS-AVSY79QT'])->save();
    Customer::create(['name' => 'Someone Else', 'status' => 'ACTIVE']);

    Livewire::test('admin.customers.manage-customers')
        ->set('search', 'AVSY79')
        ->assertViewHas('customers', fn ($customers) => $customers->total() === 1 && $customers->first()->id === $customer->id);
});

<?php

use App\Models\Bill;
use App\Models\Payment;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** Seed an existing (historical) receipt allocation to a bill, as if recorded earlier. */
function seedBillAllocation(Payment $payment, Bill $bill, string $amount): void
{
    $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => $amount]);
    $allocated = (string) $bill->paymentAllocations()->sum('amount');
    $bill->update(['status' => Decimal::compare($allocated, (string) $bill->total_charges) >= 0 ? 'PAID' : 'PARTIALLY_PAID']);
}

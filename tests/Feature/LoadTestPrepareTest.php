<?php

use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

// php artisan loadtest:prepare: the data belbur-aqua-rust's load-test expects, and never in production.

it('makes agents who can sign in and customers that M-Pesa payments for LT-0001 find', function () {
    $this->artisan('loadtest:prepare', ['--agents' => 3, '--customers' => 5, '--password' => 'load-test-password'])->assertSuccessful();
    // Again: nothing doubled.
    $this->artisan('loadtest:prepare', ['--agents' => 3, '--customers' => 5, '--password' => 'load-test-password'])->assertSuccessful();

    $agent = User::query()->where('email', 'loadtest-agent-02@belbur.invalid')->sole();
    expect($agent->role)->toBe('METER_AGENT')->and(Hash::check('load-test-password', $agent->password))->toBeTrue()
        ->and(User::query()->where('email', 'like', 'loadtest-agent-%')->count())->toBe(3)
        ->and(Customer::query()->where('previous_customer_number', 'like', 'LT-%')->count())->toBe(5)
        ->and(MeterInstallation::query()->whereNull('removed_at')->count())->toBe(5);

    // The agent's round lists them, as the load tester downloads it.
    $round = $this->actingAs($agent)->getJson(route('readings.offline.round'))->assertOk()->json();
    expect($round['meters'])->toHaveCount(5);

    // A payment notification naming LT-0003 is matched to that customer, as the load tester sends it.
    config(['mpesa.c2b.enabled' => true, 'mpesa.c2b.callback_token' => str_repeat('t', 40), 'mpesa.c2b.allowed_ips' => [], 'mpesa.c2b.auto_record' => false]);
    $this->postJson('/mpesa/c2b/'.str_repeat('t', 40).'/confirmation', [
        'TransactionType' => 'Pay Bill', 'TransID' => 'LTABCDEF12', 'TransTime' => now('Africa/Nairobi')->format('YmdHis'), 'TransAmount' => '500.00',
        'BusinessShortCode' => '600000', 'BillRefNumber' => 'LT-0003', 'MSISDN' => '254700000000', 'FirstName' => 'LOAD',
    ])->assertOk()->assertJson(['ResultCode' => '0']);
    expect(MpesaTransaction::query()->where('trans_id', 'LTABCDEF12')->value('customer_id'))
        ->toBe(Customer::query()->where('previous_customer_number', 'LT-0003')->value('id'));
});

it('refuses to run in production, or without a proper password', function () {
    $this->artisan('loadtest:prepare', ['--password' => 'short'])->assertFailed();

    app()->detectEnvironment(fn () => 'production');
    $this->artisan('loadtest:prepare', ['--password' => 'load-test-password'])->expectsOutputToContain('Not in production')->assertFailed();
    expect(User::query()->where('email', 'like', 'loadtest-agent-%')->exists())->toBeFalse();
});

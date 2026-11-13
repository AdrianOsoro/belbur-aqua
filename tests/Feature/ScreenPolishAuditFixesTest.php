<?php

use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\CustomerDirectory;
use App\Sms\PhoneNumber;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

// Fixes from the launch audit: screens, phones and wording.

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
});

it('finds a customer by phone however the number is typed', function (string $typed) {
    $customer = Customer::create(['customer_number' => 'CUS-0901', 'name' => 'Phone Search', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    Customer::create(['customer_number' => 'CUS-0902', 'name' => 'Someone Else', 'status' => 'ACTIVE', 'phone' => '0722000000']);

    expect(app(CustomerDirectory::class)->quickSearch($typed)->pluck('id')->all())->toBe([$customer->id]);
})->with(['0712345678', '+254712345678', '0712 345 678', '254 712-345-678', '712345678', '345 678']);

it('only treats phone-like searches as phone numbers', function (string $typed, ?string $digits) {
    expect(PhoneNumber::searchDigits($typed))->toBe($digits);
})->with([['+254 712 345 678', '712345678'], ['0712', null], ['07123', '7123'], ['Jane', null], ['CUS-0901', null], ['12', null]]);

it('falls back to all months when the bill-text month in the address is not a month', function (string $month) {
    Livewire::withQueryParams(['month' => $month])->test('admin.messages.bill-texts')->assertOk()->assertSet('month', '');
})->with(['2026-13', 'abc', "2026-11'--"]);

it('shows the last page with results when the page number is past the end', function () {
    foreach (range(1, 3) as $i) {
        SmsMessage::query()->create(['kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello '.$i, 'status' => 'LOGGED']);
    }

    Livewire::withQueryParams(['page' => 999])->test('admin.messages.sms-messages')->assertOk()->assertSee('Hello 3')->assertDontSee('No messages');
    Livewire::withQueryParams(['page' => 999])->test('admin.activity.activity-log')->assertOk();
    Livewire::withQueryParams(['page' => 999])->test('admin.meters.meters')->assertOk();
    Livewire::withQueryParams(['page' => 999])->test('admin.reports.finance')->assertOk();
});

it('names fields the way the form does in error messages', function () {
    $errors = Livewire::test('admin.customers.manage-customers')->call('createCustomer')
        ->set('name', 'Error Names')->set('details.kra_pin', str_repeat('A', 25))->set('details.email', 'not-an-email')
        ->call('saveCustomer')->errors();

    expect($errors->first('details.kra_pin'))->toContain('KRA PIN')->not->toContain('details')
        ->and($errors->first('details.email'))->toContain('email')->not->toContain('details');
});

it('shows how long an announcement is while it is typed', function () {
    Livewire::test('admin.messages.compose')->set('body', str_repeat('a', 500))
        ->assertSee('500 of 459 characters')->assertSee('Too long by 41 characters');
});

it('draws negative columns below the zero line instead of an empty chart', function () {
    $html = Blade::render('<x-chart.columns :labels="[\'Oct\', \'Nov\']" unit="pct" caption="NRW" :series="[[\'name\' => \'NRW\', \'color\' => \'red\', \'values\' => [-132.8, 20.0]]]" />');

    expect($html)->toContain('rounded-b-[4px]')->toContain('-150')->not->toContain('height: 0%; bottom');
});

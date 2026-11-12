<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// A misspelt placeholder would be texted to customers exactly as typed, so it is refused everywhere
// staff write a message template.

beforeEach(function () {
    config(['billing.business.mpesa_paybill' => '123456', 'billing.business.mpesa_account' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'PH-1', 'name' => 'Achieng Otieno', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    Connection::create(['connection_number' => 'PH-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'North']);
});

it('refuses an unknown placeholder in an announcement and previews the real text for one customer', function () {
    Queue::fake();
    $page = Livewire::test('admin.messages.compose')->set('audience', 'all')
        ->set('body', 'Dear {firstname}, pay {balence} now.')->call('review')
        ->assertHasErrors('body')->assertNotDispatched('modal-show')
        ->assertSee('Unknown placeholders {firstname}, {balence}');

    $page->set('body', 'Dear {first_name}, supply returns at 6pm.')->call('review')->assertHasNoErrors()
        ->assertDispatched('modal-show', name: 'confirm-campaign')
        ->assertSee('How it reads for one of them')->assertSee('Dear Achieng, supply returns at 6pm.');

    $page->set('body', 'Dear {nme}')->call('send')->assertHasErrors('body');
    expect(SmsCampaign::count())->toBe(0);
});

it('refuses an unknown placeholder in a message to one customer', function () {
    Livewire::test('admin.billing.customer-messages', ['customerId' => $this->customer->id])
        ->set('body', 'Hello {name}, your bal is {balanse}.')->call('send')->assertHasErrors('body');

    expect(SmsMessage::query()->where('customer_id', $this->customer->id)->count())->toBe(0);
});

it('refuses an unknown placeholder in an automatic text template, allowing the template\'s own', function () {
    expect(fn () => Settings::save(['sms.templates.overdue_reminder' => 'Dear {name}, {month} bill of {outstandng} is overdue.'], $this->admin))
        ->toThrow(ValidationException::class, 'Unknown placeholder {outstandng}');

    Settings::save(['sms.templates.overdue_reminder' => 'Dear {name}, {month} bill of {outstanding} is overdue. {pay}'], $this->admin);
    expect(config('sms.templates.overdue_reminder'))->toContain('{outstanding}');

    // A placeholder from another template is not filled in this one.
    expect(fn () => Settings::save(['sms.templates.payment_received' => 'Thanks {name} for {amount} on {month}.'], $this->admin))
        ->toThrow(ValidationException::class, 'Unknown placeholder {month}');
});

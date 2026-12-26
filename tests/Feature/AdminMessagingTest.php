<?php

use App\Jobs\SendSmsCampaign;
use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\SmsCampaign;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\AccountService;
use App\Sms\MessageAudience;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    config(['billing.business.mpesa_paybill' => '123456', 'billing.business.mpesa_account' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = function (string $number, array $attributes = [], ?string $zone = 'North'): Customer {
        $customer = Customer::create(array_replace(['customer_number' => $number, 'name' => 'Jane '.$number, 'status' => 'ACTIVE', 'phone' => '0712345678'], $attributes));
        Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone]);

        return $customer;
    };
});

it('fills placeholders for each customer and counts SMS parts', function () {
    $customer = ($this->customer)('MSG-1', ['name' => 'Jane Wanjiru']);

    expect(MessageTemplate::render('Hi {first_name} ({customer_number}), you owe {balance}. Paybill {paybill}.', $customer, '1500.5'))
        ->toBe('Hi Jane (MSG-1), you owe KES 1,500.50. Paybill 123456.')
        ->and(MessageTemplate::render('{balance}', $customer, '-20.00'))->toBe('KES 0.00')
        ->and(MessageTemplate::parts(str_repeat('a', 160)))->toBe(1)
        ->and(MessageTemplate::parts(str_repeat('a', 161)))->toBe(2)
        ->and(MessageTemplate::parts(str_repeat('ü', 70).'✓'))->toBe(2);
});

it('sends a message to one customer from their account and shows it there', function () {
    $customer = ($this->customer)('MSG-2');
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '250.00', 'adjustment_date' => '2026-01-01', 'reason' => 'x', 'created_by' => $this->admin->id]);

    Livewire::test('admin.billing.customer-messages', ['customerId' => $customer->id])
        ->call('send')->assertHasErrors('body')
        ->set('body', 'Hello {first_name}, your balance is {balance}.')
        ->assertSee('Hello Jane, your balance is KES 250.00.')
        ->call('send')->assertHasNoErrors()->assertDispatched('toast')
        ->assertSeeText('Sent by staff by '.$this->admin->name);

    expect(SmsMessage::query()->sole())
        ->kind->toBe('manual')->status->toBe('LOGGED')->sent_by->toBe($this->admin->id)
        ->body->toBe('Hello Jane, your balance is KES 250.00.');
    $this->get(route('admin.billing.accounts.show', $customer))->assertSee('Messages');
});

it('lets the admin stop announcements for a customer without stopping their own messages', function () {
    $customer = ($this->customer)('MSG-3');
    $page = Livewire::test('admin.billing.customer-messages', ['customerId' => $customer->id])->call('setOptOut', true);
    expect($customer->fresh()->sms_opt_out)->toBeTrue();

    $page->set('body', 'Your meter will be replaced tomorrow.')->call('send');
    expect(SmsMessage::query()->sole()->status)->toBe('LOGGED');
    $page->call('setOptOut', false);
    expect($customer->fresh()->sms_opt_out)->toBeFalse();
});

it('picks the right customers for each group', function () {
    $north = ($this->customer)('MSG-4');
    $south = ($this->customer)('MSG-5', [], 'South');
    $optedOut = ($this->customer)('MSG-6', ['sms_opt_out' => true]);
    $noPhone = ($this->customer)('MSG-7', ['phone' => null]);
    $landline = ($this->customer)('MSG-9', ['phone' => '070560459']); // nine digits, not a mobile: skipped on sending
    ($this->customer)('MSG-8', ['status' => 'INACTIVE']);
    AccountAdjustment::create(['customer_id' => $south->id, 'type' => 'OPENING_BALANCE', 'amount' => '5000.00', 'adjustment_date' => '2026-01-01', 'reason' => 'x', 'created_by' => $this->admin->id]);
    $audience = app(MessageAudience::class);
    $ids = fn (string $group, array $options = []) => $audience->query($group, $options)->orderBy('customers.id')->pluck('id')->all();

    expect($ids('all'))->toBe([$north->id, $south->id, $noPhone->id, $landline->id])
        ->and($ids('zone', ['zone' => 'South']))->toBe([$south->id])
        ->and($ids('owing', ['min_balance' => '1000']))->toBe([$south->id])
        ->and($audience->count('all'))->toBe(['recipients' => 2, 'without_phone' => 2, 'second_phones' => 0, 'shared_phone' => 1])
        ->and($optedOut)->not->toBeNull();
});

it('sends an announcement to a group once, even if the job runs again', function () {
    ($this->customer)('MSG-9');
    ($this->customer)('MSG-10', [], 'South');
    ($this->customer)('MSG-11', ['sms_opt_out' => true]);

    Livewire::test('admin.messages.compose')
        ->set('audience', 'zone')->set('zone', 'North')
        ->assertSeeText('1 customer will receive it')
        ->set('body', 'Dear {first_name}, no water on Saturday.')
        ->call('review')->assertHasNoErrors()
        ->call('send')->assertDispatched('toast')
        ->assertSee('Customers in North');

    $campaign = SmsCampaign::query()->sole();
    (new SendSmsCampaign($campaign->id))->handle(app(MessageAudience::class), app(Messenger::class), app(AccountService::class));

    expect($campaign->fresh())->status->toBe('SENT')->recipients->toBe(1)
        ->and(SmsMessage::query()->where('kind', 'announcement')->pluck('body')->all())->toBe(['Dear Jane, no water on Saturday.']);
});

it('refuses an empty group or message, and keeps the screens to administrators', function () {
    Queue::fake();
    Livewire::test('admin.messages.compose')->set('audience', 'zone')->set('zone', 'Nowhere')
        ->set('body', 'Hello')->call('review')->assertHasErrors('audience')
        ->set('audience', 'all')->set('body', '')->call('review')->assertHasErrors('body');
    Queue::assertNothingPushed();

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.messages.compose'))->assertForbidden();
});

it('says which characters make a message cost more, and what sending it costs once a price is set', function () {
    ($this->customer)('MSG-C1');
    ($this->customer)('MSG-C2');

    // Curly quotes are made plain before sending: no warning for them. An emoji is not, and doubles the cost.
    Livewire::test('admin.messages.compose')
        ->set('body', 'Water is back on ’today’ 😀 | thanks')
        ->assertSee('😀 is not in the SMS alphabet')
        ->assertDontSee('’ is not in the SMS alphabet')
        ->assertSee('| takes two places each in an SMS.')
        ->assertDontSee('Costs about');

    config(['sms.price_per_part' => '0.80']);
    Livewire::test('admin.messages.compose')
        ->set('body', 'Water is back on today. Thank you.')
        ->assertDontSee('not in the SMS alphabet')
        ->assertSee('Costs about')
        ->assertSee('1 part × 2 customers');

    expect(MessageTemplate::costlyCharacters('Hi 😀 {name} €5'))->toBe(['wide' => ['😀'], 'double' => ['{', '}', '€']]);
});

// 24 Dec 2026: three phones were on two accounts each (a landlord's, a former occupant's): an announcement to all
// customers reached them twice.
it('sends an announcement once to a shared phone, unless it is personal to each customer', function () {
    $first = ($this->customer)('MSG-20', ['name' => 'Peter Kamau']);
    $second = ($this->customer)('MSG-21', ['name' => 'Mary Atieno']);
    $own = ($this->customer)('MSG-22', ['phone' => '0722000111']);
    $send = function (string $body): SmsCampaign {
        $campaign = SmsCampaign::create(['body' => $body, 'audience' => 'all', 'audience_options' => [], 'audience_label' => 'All active customers', 'created_by' => $this->admin->id]);
        (new SendSmsCampaign($campaign->id))->handle(app(MessageAudience::class), app(Messenger::class), app(AccountService::class));

        return $campaign->fresh();
    };
    $phones = fn (SmsCampaign $c) => SmsMessage::query()->where('subject', 'like', 'campaign:'.$c->id.':%')->orderBy('id')->pluck('customer_id')->all();

    // The same words for everyone: the shared phone gets it once, for the first account.
    $same = $send('Belbur Aqua: no water on Saturday 9am to 1pm.');
    expect($phones($same))->toBe([$first->id, $own->id])->and($same->recipients)->toBe(2);
    // Run again: nobody gets it twice.
    (new SendSmsCampaign($same->id))->handle(app(MessageAudience::class), app(Messenger::class), app(AccountService::class));
    expect($phones($same))->toBe([$first->id, $own->id]);

    // With each customer's name: each account gets its own.
    $personal = $send('Dear {first_name}, no water on Saturday.');
    expect(SmsMessage::query()->where('subject', 'like', 'campaign:'.$personal->id.':%')->orderBy('id')->pluck('body')->all())
        ->toBe(['Dear Peter, no water on Saturday.', 'Dear Mary, no water on Saturday.', 'Dear Jane, no water on Saturday.']);

    // Switched off: every account.
    config(['sms.announcements_once_per_phone' => false]);
    expect($phones($send('Belbur Aqua: water is back.')))->toBe([$first->id, $second->id, $own->id]);
});

it('says on the compose screen when customers share a phone', function () {
    ($this->customer)('MSG-30');
    ($this->customer)('MSG-31');
    ($this->customer)('MSG-32', ['phone' => '0722000111']);

    Livewire::test('admin.messages.compose')->set('audience', 'all')
        ->assertSeeText('3 customers will receive it.')
        ->assertSeeText('1 shares a phone with another of them: that phone gets it once, unless the message includes their name or balance.');
});

<?php

use App\Models\Activity;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\TodayChecklist;
use App\Sms\AfricasTalkingGateway;
use App\Sms\SmsGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->token = str_repeat('d', 40);
    config(['sms.inbound_token' => $this->token, 'sms.low_balance' => '500']);
    $this->customer = Customer::create(['customer_number' => 'DL-1', 'name' => 'Delivery', 'status' => 'ACTIVE', 'phone' => '0712000999']);
    $this->message = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'bill_issued', 'phone' => '+254712000999', 'body' => 'Bill', 'status' => 'SENT', 'provider_message_id' => 'ATXid_1']);
});

it('marks a text delivered, or failed with the reason in plain words', function () {
    $this->post('/sms/delivery/'.$this->token, ['id' => 'ATXid_1', 'status' => 'Success'])->assertOk();
    expect($this->message->fresh())->status->toBe('DELIVERED')->delivered_at->not->toBeNull();

    $other = SmsMessage::query()->create(['customer_id' => $this->customer->id, 'kind' => 'bill_issued', 'phone' => '+254712000999', 'body' => 'Bill', 'status' => 'SENT', 'provider_message_id' => 'ATXid_2']);
    $this->post('/sms/delivery/'.$this->token, ['id' => 'ATXid_2', 'status' => 'Failed', 'failureReason' => 'AbsentSubscriber'])->assertOk();
    expect($other->fresh())->status->toBe('FAILED')->error->toContain('phone was off');

    // Still on the way: nothing changes. A delivered text is not undone by a late report.
    $this->post('/sms/delivery/'.$this->token, ['id' => 'ATXid_1', 'status' => 'Failed'])->assertOk();
    expect($this->message->fresh()->status)->toBe('DELIVERED');
    $this->post('/sms/delivery/wrong', ['id' => 'ATXid_1', 'status' => 'Success'])->assertNotFound();
});

it('lists texts that did not arrive and warns when the SMS credit is low', function () {
    $this->message->update(['status' => 'FAILED', 'error' => 'Not delivered: the phone was off']);
    Http::fake(['*/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 120.5000']])]);
    app()->instance(SmsGateway::class, new AfricasTalkingGateway('belbur', 'key', null, false));

    $items = collect(app(TodayChecklist::class)->items())->keyBy('key');
    expect($items)->toHaveKeys(['sms-credit', 'sms-failed'])
        ->and($items['sms-credit']['text'])->toContain('KES 120.50')
        ->and($items['sms-failed']['rows'][0]['label'])->toBe('Delivery');
});

it('leaves the credit check out of the overview, which does not show it', function () {
    Http::fake(['*/version1/user*' => Http::response(['UserData' => ['balance' => 'KES 120.5000']])]);
    app()->instance(SmsGateway::class, new AfricasTalkingGateway('belbur', 'key', null, false));

    expect(collect(app(TodayChecklist::class)->forOverview())->pluck('key'))->not->toContain('sms-credit');
    Http::assertNothingSent();
});

it('asks for the credit again only after a while, also when the check failed', function () {
    Http::fake(['*/version1/user*' => Http::response(['errorMessage' => 'The supplied authentication is invalid'], 401)]);
    app()->instance(SmsGateway::class, new AfricasTalkingGateway('belbur', 'key', null, false));

    app(TodayChecklist::class)->items();
    app(TodayChecklist::class)->items();
    Http::assertSentCount(1);

    $this->travel(6)->minutes();
    app(TodayChecklist::class)->items();
    Http::assertSentCount(2);
});

it('shows no credit warning without a provider', function () {
    expect(collect(app(TodayChecklist::class)->items())->pluck('key'))->not->toContain('sms-credit');
});

it('lets an administrator dismiss a failed text from the overview, keeping it on Messages', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'name' => 'Admin One']);
    $this->message->update(['status' => 'FAILED', 'error' => 'Not delivered: the phone was off']);
    $failedAt = $this->message->fresh()->updated_at;
    $listed = fn () => collect(app(TodayChecklist::class)->forOverview())->firstWhere('key', 'sms-failed');
    $dismiss = fn () => $this->actingAs($admin)->followingRedirects()->post(route('admin.messages.dismiss', $this->message));

    $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('1 text did not reach the customer this week.')->assertSee('Dismiss');
    $this->travel(5)->minutes();
    $dismiss()->assertOk()->assertSee('Dismissed. The text is still on Messages.')->assertDontSee('did not reach the customer');

    // Off the overview for everyone; on Messages as it was, still failed and still possible to try again.
    expect($listed())->toBeNull()->and($this->message->fresh())->status->toBe('FAILED')->error->toBe('Not delivered: the phone was off')
        ->overview_dismissed_by->toBe($admin->id)->updated_at->equalTo($failedAt)->toBeTrue();
    Livewire::test('admin.messages.sms-messages')->assertSee('Not delivered: the phone was off')->assertSee('Try again');
    expect(Activity::query()->where('action', 'dismissed')->sole())->actor_id->toBe($admin->id)->description->toContain('Failed text to Delivery');

    // Twice changes nothing more.
    $dismiss()->assertOk()->assertSee('already dismissed');
    expect(Activity::query()->where('action', 'dismissed')->count())->toBe(1);

    // Tried again later and failed again: a new problem, back on the list, and it can be dismissed again.
    $this->travel(5)->minutes();
    $this->message->fresh()->update(['status' => 'QUEUED', 'error' => null]);
    expect($listed())->toBeNull();
    $this->message->fresh()->update(['status' => 'FAILED', 'error' => 'Not delivered: the phone was off']);
    expect($listed()['rows'])->toHaveCount(1);
    $dismiss()->assertSee('Dismissed. The text is still on Messages.');
    expect($listed())->toBeNull();
});

it('keeps dismissing to administrators, and to texts that failed', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->message->update(['status' => 'FAILED', 'error' => 'x']);
    $this->actingAs($agent)->post(route('admin.messages.dismiss', $this->message))->assertForbidden();

    $this->message->update(['status' => 'SENT', 'error' => null]);
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]))->post(route('admin.messages.dismiss', $this->message))->assertRedirect(route('dashboard'));
    expect($this->message->fresh()->overview_dismissed_at)->toBeNull();
});

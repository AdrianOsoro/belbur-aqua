<?php

use App\Models\Customer;
use App\Models\SmsMessage;
use App\Queries\TodayChecklist;
use App\Sms\AfricasTalkingGateway;
use App\Sms\SmsGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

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

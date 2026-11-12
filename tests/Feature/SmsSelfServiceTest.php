<?php

use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->token = str_repeat('t', 40);
    config(['sms.inbound_token' => $this->token, 'billing.business.phone' => '0700 000 000', 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['customer_number' => 'SS-1', 'name' => 'Self Service', 'status' => 'ACTIVE', 'phone' => '0712 345 678']);
    app(AccountAdjustmentService::class)->record($this->customer, 'DEBIT_ADJUSTMENT', '1250', Carbon::now(), $admin, 'Old balance');
});

it('replies to BAL with the balance and how to pay, once per ten minutes', function () {
    $this->post('/sms/inbound/'.$this->token, ['from' => '+254712345678', 'text' => 'bal'])->assertOk();
    $this->post('/sms/inbound/'.$this->token, ['from' => '+254712345678', 'text' => 'BAL'])->assertOk();

    $messages = SmsMessage::query()->where('kind', 'self_service')->get();
    expect($messages)->toHaveCount(1)
        ->and($messages->first()->body)->toContain('SS-1')->toContain('KES 1,250.00')->toContain('522533');
});

it('answers other texts with help, ignores unknown numbers and wrong tokens', function () {
    $this->post('/sms/inbound/'.$this->token, ['from' => '+254712345678', 'text' => 'hello'])->assertOk();
    expect(SmsMessage::query()->where('kind', 'self_service')->first()->body)->toContain('text BAL');

    $this->post('/sms/inbound/'.$this->token, ['from' => '+254799999999', 'text' => 'BAL'])->assertOk();
    expect(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(1);
    $this->post('/sms/inbound/wrong-token', ['from' => '+254712345678', 'text' => 'BAL'])->assertNotFound();
});

<?php

use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\AdminNavigation;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    Cache::forget('admin-navigation-badges');
});

it('opens a menu item on the page that has something waiting, so its count leads to the work', function () {
    expect(AdminNavigation::destinations()['admin.messages.index'])->toBe('admin.messages.index');

    $customer = Customer::create(['customer_number' => 'NAV-1', 'name' => 'Nav Customer', 'status' => 'ACTIVE', 'phone' => '0712000999']);
    // A corrected bill's text held for approval (counted whatever the bill's due date).
    SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'bill_issued', 'status' => SmsMessage::HELD, 'phone' => '+254712000999', 'body' => 'Bill', 'subject_type' => 'bill_correction', 'subject_id' => 1, 'subject' => 'bill_correction:1']);
    Cache::forget('admin-navigation-badges');

    expect(AdminNavigation::destinations()['admin.messages.index'])->toBe('admin.messages.bills');
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSee('href="'.route('admin.messages.bills').'"', false)
        ->assertSee('title="All messages, Bill texts to approve, Possible leaks, New message"', false);
});

it('keeps Record payment in the same order on screen and for the keyboard', function () {
    $customer = Customer::create(['customer_number' => 'NAV-2', 'name' => 'Paying Customer', 'status' => 'ACTIVE']);
    $html = $this->actingAs($this->admin)->get(route('admin.payments.record', ['customer' => $customer->id]))->assertOk()->getContent();

    // The details form comes first in the page itself, not moved there with CSS on small screens.
    expect($html)->not->toContain('order-first')
        ->and(strpos($html, 'aria-labelledby="payment-details"'))->toBeLessThan(strpos($html, 'aria-labelledby="payment-target"'));
});

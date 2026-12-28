<?php

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
});

it('gives phones a button for the search', function () {
    $this->get(route('admin.jobs.index'))->assertOk()
        ->assertSee('data-find-open', false)
        ->assertSee('id="ba-command-palette" class="ba-command-palette" role="dialog"', false);
});

it('names the browser tab after the customer', function () {
    $customer = Customer::factory()->create(['name' => 'Sample Tab']);

    $this->get(route('admin.billing.accounts.show', $customer))->assertOk()->assertSeeInOrder(['<title>', 'Sample Tab · Belbur Aqua', '</title>'], false);
    $this->get(route('admin.jobs.index'))->assertSeeInOrder(['<title>', 'Jobs · Belbur Aqua', '</title>'], false);
});

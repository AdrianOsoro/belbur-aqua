<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// The work a page is opened for comes before its settings, uploads and background details.

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
});

it('shows errors and failed tasks before the tools on System health', function () {
    $this->get(route('admin.system.index'))->assertOk()
        ->assertSeeInOrder(['id="errors-heading"', 'id="failed-heading"', 'id="rust-heading"', 'id="receipt-key-heading"'], false);
});

it('puts the statement upload first on M-Pesa payments while nothing waits', function () {
    $this->get(route('admin.payments.mpesa'))->assertOk()
        ->assertSeeInOrder(['Upload a Paybill statement', 'id="queue-heading"'], false);
});

it('folds the filters behind one button on a phone', function (string $route, string $id) {
    $this->get(route($route))->assertOk()
        ->assertSee('aria-controls="'.$id.'"', false)
        ->assertSee('id="'.$id.'"', false);
})->with([
    ['admin.jobs.index', 'job-filters'],
    ['admin.messages.index', 'message-filters'],
    ['admin.readings.corrections', 'reading-filters'],
]);

it('leads an administrator past the graphs to the source meter form', function () {
    $this->get(route('readings.source'))->assertOk()
        ->assertSee('href="#source-form"', false)->assertSee('id="source-form"', false);
});

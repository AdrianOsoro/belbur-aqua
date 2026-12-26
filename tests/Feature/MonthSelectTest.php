<?php

use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

// Months are picked from a list: the browser's own month box has no picker in Firefox and Safari on a computer.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-27 10:00', 'Africa/Nairobi'));
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
});

it('lists the last two years of months, newest first, with none to come', function (string $component) {
    Livewire::test($component)->assertSeeInOrder(['>December 2026<', '>November 2026<', '>January 2025<'], false)
        ->assertDontSee('>January 2027<', false)->assertDontSee('>December 2024<', false)->assertDontSee('type="month"', false);
})->with(['admin.reports.water-statistics', 'admin.money.money-flow', 'admin.money.expenses', 'admin.billing.billing-run',
    'admin.reports.cash-up', 'admin.reports.bank-statement', 'meter-readings.source-readings']);

it('shows the month picked, even one older than the list', function () {
    Livewire::test('admin.reports.water-statistics')->set('month', '2026-10')->assertSee('Where the water went in October 2026');
    Livewire::withQueryParams(['month' => '2023-05'])->test('admin.reports.water-statistics')
        ->assertSeeHtml('<option value="2023-05"')->assertSee('Where the water went in May 2023');
});

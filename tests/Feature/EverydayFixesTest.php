<?php

use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\ExpenseService;
use App\Support\BusinessDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
});

it('says the unit the plant log expects, whatever was tested last', function () {
    Livewire::test('admin.plant.plant-log')
        ->assertSee('Value (h)')
        ->set('measure', 'CHEMICAL_KG')->assertSee('Value (kg)')
        ->set('measure', 'PH')->assertDontSee('Value (');

    Livewire::test('admin.plant.plant-log')->set('measure', 'E_COLI')->set('value', '0')->call('save')->assertHasNoErrors();
    Livewire::test('admin.plant.plant-log')->assertSee('Value (h)');
});

it('opens the staff form as its own block, so it can take the cursor', function () {
    Livewire::test('admin.staff.manage-staff')->call('edit', auth()->id())->assertSeeHtml('wire:key="staff-form-'.auth()->id().'-none"');
});

it('opens one cost from Money flow with only its expenses, and the whole month\'s total', function () {
    [$fuel, $rent] = collect(['Sample fuel', 'Sample rent'])->map(fn ($name) => ExpenseCategory::query()->create(['name' => $name, 'active' => true]))->all();
    $spend = fn ($category, $amount, $payee) => app(ExpenseService::class)
        ->record(BusinessDate::today(), $category->id, $amount, 'CASH', ['payee' => $payee, 'reference' => null, 'notes' => null], auth()->user());
    $spend($fuel, '1500', 'Fuel seller');
    $spend($rent, '4000', 'Landlord');

    $this->get(route('admin.money-flow'))->assertOk()->assertSee('only='.$fuel->id.'#month-heading', false);
    Livewire::withQueryParams(['only' => (string) $fuel->id])->test('admin.money.expenses')
        ->assertSee('Fuel seller')->assertDontSee('Landlord')->assertSee('5,500')
        ->set('only', '')->assertSee('Landlord');
});

<?php

use App\Models\User;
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

<?php

use App\Models\Customer;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
});

it('provides a component-scoped scroll listener on every mount', function () {
    foreach (range(1, 2) as $mount) {
        $component = Livewire::test('admin.customers.manage-customers');
        $scripts = $component->effects['scripts'] ?? [];

        expect($scripts)->toHaveCount(1);
        expect(array_values($scripts)[0])
            ->toContain("\$wire.on('customer-selected'")
            ->toContain("\$wire.\$el.querySelector('#customer-details')")
            ->not->toContain('livewire:init')
            ->not->toContain('Livewire.on');

        $component->call('$refresh');

        expect($component->effects['scripts'] ?? [])->toBe([]);
    }
});

it('renders the selected details and dispatches scrolling after repeated directory updates', function () {
    $first = Customer::factory()->create(['customer_number' => 'SCROLL-FIRST', 'name' => 'Scroll First']);
    $second = Customer::factory()->create(['customer_number' => 'SCROLL-SECOND', 'name' => 'Scroll Second']);

    $component = Livewire::test('admin.customers.manage-customers')
        ->set('search', 'Scroll')
        ->call('$refresh');

    foreach ([$first, $second, $second] as $customer) {
        $component->call('selectCustomer', $customer->id)
            ->assertSet('selectedCustomerId', $customer->id)
            ->assertSet('showForm', false)
            ->assertViewHas('selectedCustomer', fn ($selected) => $selected->is($customer))
            ->assertSeeHtml('id="customer-details"')
            ->assertDispatched('customer-selected')
            ->assertHasNoErrors();

        $component->call('$refresh')->assertNotDispatched('customer-selected');
    }

    $component->call('closeCustomer')
        ->assertSet('selectedCustomerId', null)
        ->assertDontSeeHtml('id="customer-details"')
        ->call('selectCustomer', $first->id)
        ->assertSeeHtml('id="customer-details"')
        ->assertDispatched('customer-selected');
});

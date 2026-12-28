<?php

use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function captureCustomerConnectionQueries(Closure $action): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $component = $action();

        return [$component, collect(DB::getQueryLog())->pluck('query')];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create([
        'customer_number' => 'CONNECTION-READ-CUSTOMER', 'name' => 'Connection reads', 'status' => 'ACTIVE',
    ]);
    $this->addInstallation = function (Customer $customer, int $number) {
        $connection = $customer->connections()->create([
            'connection_number' => 'CONNECTION-READ-'.$number, 'status' => 'ACTIVE',
        ]);
        $meter = Meter::create(['meter_number' => 'CONNECTION-READ-METER-'.$number, 'status' => 'INSTALLED']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => $meter->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
        ]);
    };
    $this->installation = ($this->addInstallation)($this->customer, 1);
    $this->parentUi = fn () => Livewire::test('admin.customers.customer-connections', [
        'customerId' => $this->customer->id,
    ]);
    $this->replacementUi = fn (?string $replacementToken = null) => Livewire::test('admin.customers.replace-meter', [
        'customerId' => $this->customer->id, 'connectionId' => $this->installation->connection_id,
        'installationId' => $this->installation->id, 'replacementToken' => $replacementToken, 'openOnMount' => true,
    ]);
});

it('keeps initial and refresh reads fixed as active connections grow', function () {
    $counts = [];
    foreach ([1, 12] as $size) {
        if ($size > 1) {
            foreach (range(2, $size) as $number) {
                ($this->addInstallation)($this->customer, $number);
            }
        }

        [$component, $initial] = captureCustomerConnectionQueries($this->parentUi);
        [$component, $refresh] = captureCustomerConnectionQueries(fn () => $component->call('$refresh'));
        foreach ([$initial, $refresh] as $queries) {
            $reads = $queries->filter(fn ($sql) => preg_match('/from "(customers|connections|meter_installations|meters|bills|meter_readings)"/', $sql));
            expect($reads)->toHaveCount(4);
            foreach (['customers', 'connections', 'meter_installations', 'meters'] as $table) {
                expect($reads->filter(fn ($sql) => str_contains($sql, 'from "'.$table.'"')))->toHaveCount(1);
            }
            expect($reads->first(fn ($sql) => str_contains($sql, 'from "meter_installations"')))
                ->toContain('"connection_id" in (')->not->toContain('limit 1');
            $counts[] = $reads->count();
        }
        $component->assertSet('selectedInstallationId', null)->assertDontSeeLivewire('admin.customers.replace-meter');
    }
    expect(array_unique($counts))->toBe([4]);
});

it('mounts only the selected row and opens it on that click, including switching rows', function () {
    $second = ($this->addInstallation)($this->customer, 2);
    $component = ($this->parentUi)()->call('selectReplacement', $this->installation->id)
        ->assertSet('selectedInstallationId', $this->installation->id)
        ->assertSeeLivewire('admin.customers.replace-meter')->assertSee('Confirm replacement')
        ->assertSee('Current meter:')->assertSee('Record the final reading')->assertSee('customer’s account');
    expect(substr_count($component->html(), 'wire:submit="save"'))->toBe(1);

    $component->call('selectReplacement', $second->id)
        ->assertSet('selectedInstallationId', $second->id)
        ->assertSet('selectedConnectionId', $second->connection_id)->assertSee('Confirm replacement');
    expect(substr_count($component->html(), 'wire:submit="save"'))->toBe(1);
});

it('cancels, removes the selected child, and reopens the same row cleanly', function () {
    $parent = ($this->parentUi)()->call('selectReplacement', $this->installation->id);
    $token = $parent->get('replacementToken');
    ($this->replacementUi)($token)->assertSet('showForm', true)->call('save')->assertHasErrors()
        ->call('cancel')->assertSet('showForm', false)->assertHasNoErrors()
        ->assertDontSee('Replace meter')
        ->assertDispatched('meter-replacement-cancelled',
            customerId: $this->customer->id, installationId: $this->installation->id, replacementToken: $token);
    $parent->dispatch('meter-replacement-cancelled',
        customerId: $this->customer->id, installationId: $this->installation->id, replacementToken: $token)
        ->assertSet('selectedInstallationId', null)->assertSet('replacementToken', null)
        ->assertDontSeeLivewire('admin.customers.replace-meter')
        ->call('selectReplacement', $this->installation->id)->assertSee('Confirm replacement');
    expect($parent->get('replacementToken'))->not->toBe($token);
});

it('ignores late events from other rows form lifetimes or customers without discarding the selected form', function (string $event, bool $reselectOriginal) {
    $second = ($this->addInstallation)($this->customer, 2);
    $parent = ($this->parentUi)()->call('selectReplacement', $this->installation->id);
    $oldToken = $parent->get('replacementToken');
    $parent->call('selectReplacement', $second->id);
    if ($reselectOriginal) {
        $parent->call('selectReplacement', $this->installation->id);
    }
    $currentId = $reselectOriginal ? $this->installation->id : $second->id;
    $currentToken = $parent->get('replacementToken');

    $parent->dispatch($event, customerId: $this->customer->id,
        installationId: $this->installation->id, replacementToken: $oldToken)
        ->assertSet('selectedInstallationId', $currentId)->assertSet('replacementToken', $currentToken)
        ->assertSeeHtml('wire:name="admin.customers.replace-meter"')
        ->assertSeeHtml('wire:key="replace-meter-'.$currentToken.'"');
    $parent->set('successMessage', null)
        ->dispatch($event, customerId: $this->customer->id + 1,
            installationId: $currentId, replacementToken: $currentToken)
        ->assertSet('selectedInstallationId', $currentId)->assertSet('successMessage', null)
        ->assertSeeHtml('wire:name="admin.customers.replace-meter"')
        ->assertSeeHtml('wire:key="replace-meter-'.$currentToken.'"');
})->with([
    ['meter-replacement-cancelled', false], ['meter-replaced', false],
    ['meter-replacement-cancelled', true], ['meter-replaced', true],
]);

it('rejects foreign, retired, and missing selections', function (string $state) {
    $id = $this->installation->id;
    if ($state === 'foreign') {
        $other = Customer::create(['customer_number' => 'FOREIGN', 'name' => 'Foreign', 'status' => 'ACTIVE']);
        $id = ($this->addInstallation)($other, 2)->id;
    } elseif ($state === 'retired') {
        $this->installation->update(['removed_at' => '2026-10-10']);
    } else {
        $this->installation->delete();
    }

    ($this->parentUi)()->call('selectReplacement', $id)->assertNotFound();
})->with(['foreign', 'retired', 'missing']);

it('does not allow client updates to replacement identifiers', function (string $component, string $property) {
    $ui = $component === 'parent' ? ($this->parentUi)() : ($this->replacementUi)();

    expect(fn () => $ui->set($property, 999999))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    ['parent', 'customerId'],
    ['parent', 'selectedInstallationId'],
    ['parent', 'selectedConnectionId'],
    ['child', 'customerId'],
    ['child', 'connectionId'],
    ['child', 'installationId'],
]);

it('locks form lifetime tokens against client reassignment', function (string $component) {
    $ui = $component === 'parent' ? ($this->parentUi)() : ($this->replacementUi)();

    expect(fn () => $ui->set('replacementToken', 'forged-token'))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with(['parent', 'child']);

it('rechecks customer ownership when a selected child opens or saves', function (string $action) {
    $component = $action === 'save' ? ($this->replacementUi)()
        ->set('oldMeterFinalReading', '100')->set('newMeterNumber', 'OWNERSHIP-NEW')
        ->set('newMeterInitialReading', '0')->set('replacementReason', 'Damaged') : Livewire::test('admin.customers.replace-meter', [
            'customerId' => $this->customer->id, 'connectionId' => $this->installation->connection_id,
            'installationId' => $this->installation->id,
        ]);
    $other = Customer::create(['customer_number' => 'MOVED', 'name' => 'Moved', 'status' => 'ACTIVE']);
    $this->installation->connection()->update(['customer_id' => $other->id]);
    $component->call($action)->assertNotFound()->assertNotDispatched('meter-replaced');
    expect(Meter::where('meter_number', 'OWNERSHIP-NEW')->exists())->toBeFalse();
})->with(['openForm', 'save']);

it('refreshes history and preserves the success message after replacement', function () {
    $parent = ($this->parentUi)()->call('selectReplacement', $this->installation->id);
    $token = $parent->get('replacementToken');
    ($this->replacementUi)($token)->set('oldMeterFinalReading', '100')->set('newMeterNumber', 'CONNECTION-NEW')
        ->set('newMeterInitialReading', '5')->set('replacementReason', 'Damaged')->call('save')
        ->assertHasNoErrors()->assertDispatched('meter-replaced',
            customerId: $this->customer->id, installationId: $this->installation->id, replacementToken: $token);

    $parent->dispatch('meter-replaced', customerId: $this->customer->id,
        installationId: $this->installation->id, replacementToken: $token)
        ->assertSet('selectedInstallationId', null)
        ->assertDontSeeLivewire('admin.customers.replace-meter')
        ->assertSee('Meter replaced successfully. Any unpaid bills remain on the customer’s account.')
        ->assertSee('CONNECTION-NEW')->assertSee('Retired')->assertSee('Damaged')
        ->assertViewHas('customer', fn ($customer) => $customer->connections->first()->meterInstallations->count() === 2);
    $new = $this->customer->connections()->first()->meterInstallations()->whereNull('removed_at')->firstOrFail();
    $parent->call('selectReplacement', $new->id)->assertSee('Confirm replacement')->assertSet('successMessage', null);
});

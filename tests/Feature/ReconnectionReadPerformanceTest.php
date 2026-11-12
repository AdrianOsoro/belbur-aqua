<?php

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);

    $this->makeConnection = function (
        string $number,
        string $status = 'DISCONNECTED',
        string $customerStatus = 'ACTIVE'
    ): Connection {
        $customer = Customer::create([
            'customer_number' => 'C-'.$number,
            'name' => 'Customer '.$number,
            'phone' => '0700000000',
            'status' => $customerStatus,
        ]);

        return Connection::create([
            'customer_id' => $customer->id,
            'connection_number' => $number,
            'zone' => 'Belbur',
            'address' => 'Test Address',
            'connected_at' => '2026-01-01',
            'status' => $status,
        ]);
    };

    $this->makeEvent = function (
        Connection $connection,
        string $date,
        string $type = 'DISCONNECTION',
        ?string $reason = null,
        ?string $notes = null
    ): ConnectionStatusEvent {
        return ConnectionStatusEvent::create([
            'connection_id' => $connection->id,
            'event_type' => $type,
            'effective_date' => $date,
            'reason' => $reason,
            'notes' => $notes,
            'created_by' => $this->admin->id,
        ]);
    };

    $this->mixedHistory = function (Connection $connection): ConnectionStatusEvent {
        ($this->makeEvent)($connection, '2026-01-01', reason: 'Older reason');
        ($this->makeEvent)($connection, '2026-10-04', reason: 'Earlier same-date reason');
        $latest = ($this->makeEvent)(
            $connection,
            '2026-10-04',
            reason: 'Latest disconnection reason',
            notes: 'Latest disconnection notes',
        );
        ($this->makeEvent)($connection, '2026-03-01', reason: 'Backdated higher-ID reason');
        ($this->makeEvent)($connection, '2026-10-05', 'RECONNECTION', 'Later reconnection reason');
        ($this->makeEvent)($connection, '2026-10-04', 'RECONNECTION', 'Same-date reconnection reason');

        return $latest;
    };
});

it('selects the latest disconnection by effective date then id for lazy and eager reads', function () {
    $connection = ($this->makeConnection)('RELATION');
    $latest = ($this->mixedHistory)($connection);

    expect($connection->latestDisconnection?->id)->toBe($latest->id)
        ->and($connection->latestDisconnection?->event_type)->toBe('DISCONNECTION');

    $loaded = Connection::with('latestDisconnection')->findOrFail($connection->id);

    expect($loaded->relationLoaded('latestDisconnection'))->toBeTrue()
        ->and($loaded->relationLoaded('statusEvents'))->toBeFalse()
        ->and($loaded->latestDisconnection?->id)->toBe($latest->id)
        ->and($loaded->latestDisconnection?->effective_date->toDateString())->toBe('2026-10-04')
        ->and($connection->statusEvents()->count())->toBe(6);
});

it('preserves the displayed worklist and review details using the same loaded objects', function () {
    $connection = ($this->makeConnection)('DISPLAY');
    $latest = ($this->mixedHistory)($connection);

    $component = Livewire::test('admin.service-management.reconnections')
        ->assertSee('Customer DISPLAY')
        ->assertSee('C-DISPLAY')
        ->assertSee('04 Oct 2026')
        ->assertSee('Latest disconnection reason')
        ->assertDontSee('Latest disconnection notes')
        ->assertDontSee('Older reason')
        ->assertDontSee('Earlier same-date reason')
        ->assertDontSee('Backdated higher-ID reason')
        ->assertDontSee('Later reconnection reason')
        ->assertDontSee('Same-date reconnection reason')
        ->call('selectConnection', $connection->id)
        ->assertSee('Latest disconnection notes')
        ->assertViewHas('lastDisconnection', fn ($event) => $event?->id === $latest->id);

    $listed = $component->viewData('connections')->find($connection->id);

    expect($listed->relationLoaded('customer'))->toBeTrue()
        ->and($listed->relationLoaded('latestDisconnection'))->toBeTrue()
        ->and($listed->relationLoaded('statusEvents'))->toBeFalse()
        ->and($component->viewData('selectedConnection'))->toBe($listed)
        ->and($component->viewData('lastDisconnection'))->toBe($listed->latestDisconnection);
});

it('keeps connections without disconnection history eligible and renders empty history safely', function (bool $hasReconnection) {
    $connection = ($this->makeConnection)('NO-HISTORY');
    if ($hasReconnection) {
        ($this->makeEvent)($connection, '2026-10-05', 'RECONNECTION', 'Reconnection-only reason');
    }

    expect($connection->latestDisconnection)->toBeNull();

    $component = Livewire::test('admin.service-management.reconnections')
        ->assertViewHas('connections', fn ($rows) => $rows->modelKeys() === [$connection->id]
            && $rows->first()->relationLoaded('latestDisconnection')
            && $rows->first()->latestDisconnection === null)
        ->assertSee('NO-HISTORY')
        ->assertSee('—')
        ->call('selectConnection', $connection->id)
        ->assertViewHas('lastDisconnection', fn ($event) => $event === null)
        ->assertDontSee('Disconnected:')
        ->assertDontSee('Reason:')
        ->assertDontSee('Reconnection-only reason');

    expect($component->viewData('selectedConnection'))
        ->toBe($component->viewData('connections')->first());
})->with([
    'no events' => [false],
    'only reconnection events' => [true],
]);

it('preserves status eligibility search fields and the trimmed threshold ordering, listing every disconnected connection', function () {
    $ids = [];
    for ($index = 51; $index >= 0; $index--) {
        $ids[$index] = ($this->makeConnection)(sprintf('WORK-%03d', $index))->id;
    }
    ksort($ids);
    // Every one of the 52, in order: the list used to stop at 50 without saying so.
    $all = array_values($ids);

    $target = ($this->makeConnection)('ZZ-SEARCH', customerStatus: 'INACTIVE');
    $target->update(['zone' => 'Needle Sector']);
    $target->customer()->update([
        'name' => 'Needle Person',
        'customer_number' => 'CUST-NEEDLE',
        'phone' => '0712345678',
    ]);

    foreach (['ACTIVE', 'PENDING', 'CLOSED'] as $status) {
        $excluded = ($this->makeConnection)('EXCLUDED-'.$status, $status);
        ($this->mixedHistory)($excluded);
    }

    // The search target sorts last (ZZ-…) and is disconnected too, so it is listed after the 52.
    $all[] = $target->id;

    $component = Livewire::test('admin.service-management.reconnections')
        ->assertViewHas('connections', fn ($rows) => $rows->modelKeys() === $all)
        ->set('search', ' x ')
        ->assertViewHas('connections', fn ($rows) => $rows->modelKeys() === $all)
        ->set('search', ' excluded ')
        ->assertViewHas('connections', fn ($rows) => $rows->isEmpty())
        ->set('search', ' no matching connection ')
        ->assertViewHas('connections', fn ($rows) => $rows->isEmpty());

    foreach ([' zZ ', ' zz-search ', ' needle sector ', ' needle person ', ' cust-needle ', ' 071234 '] as $search) {
        $component->set('search', $search)
            ->assertViewHas('connections', fn ($rows) => $rows->modelKeys() === [$target->id]);
    }
});

it('preserves a server-selected review outside the worklist after search or external status changes', function (string $scenario) {
    $status = in_array($scenario, ['ACTIVE', 'PENDING', 'CLOSED'], true) ? $scenario : 'DISCONNECTED';
    $connection = ($this->makeConnection)('ZZ-SELECTED');
    $latest = ($this->mixedHistory)($connection);

    $component = Livewire::test('admin.service-management.reconnections')
        ->call('selectConnection', $connection->id);
    // Simulate another operator changing service state while this review remains open.
    $connection->update(['status' => $status]);
    if ($scenario === 'search') {
        $component->set('search', 'no matching connection');
    }

    $component->call('$refresh')
        ->assertViewHas('connections', fn ($rows) => ! $rows->contains('id', $connection->id))
        ->assertViewHas('selectedConnection', fn ($selected) => $selected?->id === $connection->id
            && $selected->relationLoaded('customer')
            && $selected->relationLoaded('latestDisconnection')
            && ! $selected->relationLoaded('statusEvents'))
        ->assertViewHas('lastDisconnection', fn ($event) => $event?->id === $latest->id)
        ->assertSee('Customer ZZ-SELECTED')
        ->assertSee('04 Oct 2026')
        ->assertSee('Latest disconnection reason')
        ->assertSee('Latest disconnection notes')
        ->assertDontSee('Backdated higher-ID reason')
        ->assertDontSee('Later reconnection reason');

    expect($component->viewData('lastDisconnection'))
        ->toBe($component->viewData('selectedConnection')->latestDisconnection);
})->with(['search', 'ACTIVE', 'PENDING', 'CLOSED']);

it('rejects selection of a missing connection and client tampering with the locked selection', function () {
    $connection = ($this->makeConnection)('REMOVED');
    $id = $connection->id;
    $connection->delete();

    $component = Livewire::test('admin.service-management.reconnections');
    $component->call('selectConnection', $id)->assertNotFound();
    expect(fn () => Livewire::test('admin.service-management.reconnections')->set('selectedConnectionId', $id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('bounds event hydration and uses one query per relation regardless of worklist size or selected history', function (int $count, bool $selectWithoutHistory) {
    $connections = collect();
    $latestIds = [];
    for ($index = 0; $index < $count; $index++) {
        $connection = ($this->makeConnection)(sprintf('PERF-%03d', $index));
        $connections->push($connection);
        if ($count === 1 || $index < $count - 1) {
            $latestIds[$connection->id] = ($this->mixedHistory)($connection)->id;
        }
    }
    $selected = $selectWithoutHistory ? $connections->last() : $connections->first();
    $component = Livewire::test('admin.service-management.reconnections')
        ->call('selectConnection', $selected->id);
    $retrievedEvent = 'eloquent.retrieved: '.ConnectionStatusEvent::class;

    Event::fakeFor(function () use ($component, $count, $selected, $latestIds, $retrievedEvent) {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $component->call('$refresh');
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        Event::assertDispatchedTimes($retrievedEvent, count($latestIds));
        foreach (['connections', 'customers', 'connection_status_events'] as $table) {
            expect($queries->filter(fn ($sql) => str_contains($sql, 'from "'.$table.'"')))->toHaveCount(1);
        }

        $rows = $component->viewData('connections');
        expect($rows)->toHaveCount($count);
        foreach ($rows as $row) {
            expect($row->relationLoaded('customer'))->toBeTrue()
                ->and($row->relationLoaded('latestDisconnection'))->toBeTrue()
                ->and($row->relationLoaded('statusEvents'))->toBeFalse()
                ->and($row->latestDisconnection?->id)->toBe($latestIds[$row->id] ?? null);
        }

        $listed = $rows->find($selected->id);
        expect($component->viewData('selectedConnection'))->toBe($listed)
            ->and($component->viewData('lastDisconnection'))->toBe($listed->latestDisconnection);
    }, [$retrievedEvent]);
})->with([
    'one connection' => [1, false],
    'fifty connections with selected history' => [50, false],
    'fifty connections with no selected history' => [50, true],
]);

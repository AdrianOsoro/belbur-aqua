<?php

use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\DataHealthService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create([
        'customer_number' => 'WORKSPACE-CUSTOMER', 'name' => 'Workspace Health Customer', 'status' => 'ACTIVE',
    ]);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'WORKSPACE-CONNECTION', 'status' => 'ACTIVE',
    ]);
    $this->meter = Meter::create(['meter_number' => 'WORKSPACE-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.3000', 'created_by' => $this->admin->id,
    ]);
    $this->tariff = TariffSchedule::create([
        'name' => 'Workspace tariff', 'effective_from' => '2026-01-01', 'standing_fee' => '0.20',
        'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $this->tariff->brackets()->create([
        'min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '0.10',
    ]);
    $this->createReading = function (array $overrides = []): MeterReading {
        return MeterReading::create(array_replace([
            'meter_installation_id' => $this->installation->id,
            'billing_period' => '2026-02-01', 'reading_date' => '2026-02-01',
            'reading_value' => '0.4000', 'reading_purpose' => 'BILLING', 'recorded_by' => $this->admin->id,
        ], $overrides));
    };
    $this->createMissingBills = function (int $count): array {
        $readings = [];
        for ($index = 0; $index < $count; $index++) {
            $period = Carbon::parse('2026-02-01')->addMonths($index)->toDateString();
            $readings[] = ($this->createReading)(['billing_period' => $period, 'reading_date' => $period]);
        }

        return $readings;
    };
    $this->failure = fn (string $type) => $type === 'query'
        ? new QueryException('pgsql', 'select secret_column from private_health_table', ['private-binding'], new RuntimeException('SQLSTATE[08006] private-health-detail'))
        : new RuntimeException('private-health-detail');
    $this->zeroCounts = array_fill_keys(array_keys(app(DataHealthService::class)->checks()), 0);
});

it('redirects guests to login on the data health route', function () {
    expect(route('admin.reports.data-health', absolute: false))->toBe('/admin/reports/data-health');
    $this->get(route('admin.reports.data-health'))->assertRedirect(route('login'));
});

it('forbids non-admin and inactive accounts at the route', function (string $role, bool $active) {
    $user = User::factory()->create(['role' => $role, 'active' => $active]);
    $this->actingAs($user)->get(route('admin.reports.data-health'))->assertForbidden();
})->with([
    'meter agent' => ['METER_AGENT', true],
    'inactive admin' => ['ADMIN', false],
    'inactive meter agent' => ['METER_AGENT', false],
]);

it('allows an active admin through the actual route', function () {
    $this->actingAs($this->admin)->get(route('admin.reports.data-health'))
        ->assertOk()->assertSeeText('Data Health')->assertSeeText('Refresh checks');
});

it('forbids unauthorized direct Livewire mounts even without route middleware', function (string $identity) {
    if ($identity !== 'guest') {
        $this->actingAs(User::factory()->create([
            'role' => $identity === 'agent' ? 'METER_AGENT' : 'ADMIN',
            'active' => $identity !== 'inactive',
        ]));
    }
    Livewire::test('admin.reports.data-health')->assertForbidden();
})->with(['guest', 'agent', 'inactive']);

it('rechecks authorization on subsequent Livewire actions', function (string $change) {
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.reports.data-health');
    $this->admin->update($change === 'inactive' ? ['active' => false] : ['role' => 'METER_AGENT']);
    $component->call('refreshReport')->assertForbidden();
})->with(['inactive', 'agent']);

it('shows clean counts and defaults when all checks are zero', function () {
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')
        ->assertSet('counts', $this->zeroCounts)
        ->assertSet('check', 'billing_without_bill')->assertSet('perPage', 25)
        ->assertSet('lastScanAt', fn ($value) => is_string($value) && $value !== '')
        ->assertSeeText('No issues found in the checks below.')
        ->assertSeeText('No findings for this check.')
        ->assertSeeText('A clear report is not a complete audit of the system.')
        ->assertSeeText('Warning · review context');
});

it('defaults to the first nonzero check and renders expected actual and real review links', function () {
    $reading = ($this->createReading)();
    $bill = app(BillingService::class)->createBill($reading, '0.3000');
    $bill->update(['total_charges' => '0.22']);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.reports.data-health')
        ->assertSet('check', 'bill_reading_mismatch')
        ->assertSet('counts.bill_reading_mismatch', 1)
        ->assertSeeText('1 finding occurrences need review.')
        ->assertSeeText('Showing 1–1 of 1 findings')
        ->assertSeeText($bill->bill_number)->assertSeeText($this->customer->name)
        ->assertSeeText('Expected')->assertSeeText('Actual')
        ->assertSeeText('total=0.21')->assertSeeText('total=0.22')
        ->assertSeeHtml('href="'.route('admin.billing.accounts.show', ['customer' => $this->customer->id]).'"')
        ->assertSeeHtml('href="'.route('admin.readings.corrections', ['search' => '#'.$reading->id]).'"')
        ->assertSeeText('Review reading #'.$reading->id);
    $component->assertViewHas('findings', fn ($page) => $page instanceof LengthAwarePaginator
        && $page->total() === 1 && $page->items()[0]->reading_id === $reading->id);
});

it('renders nullable values and omits reading correction links for connection findings', function () {
    $this->installation->update(['removed_at' => '2026-02-01']);
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')
        ->assertSet('check', 'active_connection_without_meter')
        ->assertSet('counts.active_connection_without_meter', 1)
        ->assertSeeText('Active installation')->assertSeeText('No active installation')
        ->assertSeeHtml('href="'.route('admin.billing.accounts.show', ['customer' => $this->customer->id]).'"')
        ->assertDontSeeText('Review reading #');
    // A missing bill has a reading link but a nullable actual value.
    ($this->createReading)();
    Livewire::test('admin.reports.data-health')
        ->assertSet('check', 'billing_without_bill')->assertSeeText('Linked bill')->assertSeeText('None');
});

it('prefills exact corrections search from the actual GET review link', function () {
    $reading = ($this->createReading)(['reading_value' => '64.9490']);
    ($this->createReading)(['reading_purpose' => 'MONITORING', 'reading_value' => '68.9399']);
    $this->actingAs($this->admin);
    $url = route('admin.readings.corrections', ['search' => '#'.$reading->id]);
    Livewire::test('admin.reports.data-health')->assertSeeHtml('href="'.$url.'"');
    $response = $this->get($url)->assertOk()
        ->assertSeeText('Showing 1–1 of 1 readings')
        ->assertSeeText('64.9490')->assertDontSeeText('68.9399');
    preg_match_all('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
    $searches = [];
    foreach ($matches[1] as $encodedSnapshot) {
        $snapshot = json_decode(html_entity_decode($encodedSnapshot, ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        if (array_key_exists('search', $snapshot['data'])) {
            $searches[] = $snapshot['data']['search'];
        }
    }
    expect($searches)->toContain('#'.$reading->id);
});

it('paginates findings using each supported page size with exact totals', function (int $perPage, int $count) {
    $readings = ($this->createMissingBills)(61);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.reports.data-health')
        ->set('perPage', $perPage)->assertSet('perPage', $perPage)
        ->assertViewHas('findings', fn ($page) => $page->perPage() === $perPage
            && $page->count() === $count && $page->total() === 61 && $page->currentPage() === 1)
        ->assertSeeText("Showing 1–{$count} of 61 findings");
    if ($perPage < 100) {
        $component->call('gotoPage', 2)
            ->assertViewHas('findings', fn ($page) => $page->currentPage() === 2
                && $page->items()[0]->record_id === $readings[$perPage]->id)
            ->assertViewHas('findings', fn ($page) => ! in_array($readings[0]->id, array_column($page->items(), 'record_id'), true));
    }
})->with(['25' => [25, 25], '50' => [50, 50], '100' => [100, 61]]);

it('resets pagination on check page size and refresh changes', function (string $action) {
    ($this->createMissingBills)(61);
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.reports.data-health')
        ->call('gotoPage', 2)->assertSet('paginators.page', 2);
    match ($action) {
        'check' => $component->set('check', 'monitoring_with_bill')->assertSet('check', 'monitoring_with_bill'),
        'perPage' => $component->set('perPage', 50)->assertSet('perPage', 50),
        'refresh' => $component->call('refreshReport'),
    };
    $component->assertSet('paginators.page', 1)
        ->assertViewHas('findings', fn ($page) => $page->currentPage() === 1)->assertHasNoErrors();
})->with(['check', 'perPage', 'refresh']);

it('resets invalid checks and displays a safe validation error', function () {
    ($this->createMissingBills)(26);
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->call('gotoPage', 2)
        ->set('check', 'private_table; DROP TABLE bills')
        ->assertSet('check', 'billing_without_bill')->assertSet('paginators.page', 1)
        ->assertHasErrors(['check'])->assertSeeText('Choose a supported health check.')
        ->assertDontSeeText('private_table; DROP TABLE bills')
        ->set('check', 'bill_status_mismatch')->assertHasNoErrors();
});

it('normalizes unsupported page sizes and resets pagination', function (int $perPage) {
    ($this->createMissingBills)(26);
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->call('gotoPage', 2)
        ->set('perPage', $perPage)->assertSet('perPage', 25)->assertSet('paginators.page', 1)
        ->assertViewHas('findings', fn ($page) => $page->perPage() === 25 && $page->total() === 26);
})->with([0, -1, 26, 1000]);

it('refreshes counts and the scan timestamp after external data changes', function () {
    $this->actingAs($this->admin);
    $this->travelTo(Carbon::parse('2026-10-11 10:00:00'));
    $component = Livewire::test('admin.reports.data-health')->assertSet('lastScanAt', '11 Oct 2026 10:00:00');
    ($this->createReading)();
    $component->call('$refresh')->assertSet('counts.billing_without_bill', 0);
    $this->travelTo(Carbon::parse('2026-10-11 10:01:00'));
    $component->call('refreshReport')->assertSet('counts.billing_without_bill', 1)
        ->assertSet('lastScanAt', '11 Oct 2026 10:01:00')->assertSeeText('1 finding occurrences need review.');
});

it('does not recalculate summary while paging switching checks or rerendering', function () {
    ($this->createMissingBills)(61);
    $this->partialMock(DataHealthService::class, function ($mock) {
        $mock->shouldReceive('summary')->once()->passthru();
        $mock->shouldReceive('findings')->atLeast()->times(5)->passthru();
    });
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->assertSet('counts.billing_without_bill', 61)
        ->call('gotoPage', 2)->set('perPage', 50)->set('check', 'monitoring_with_bill')
        ->call('$refresh')->assertSet('counts.billing_without_bill', 61);
});

it('locks scan metadata against browser tampering', function (string $property, mixed $value) {
    $this->actingAs($this->admin);
    $component = Livewire::test('admin.reports.data-health');
    expect(fn () => $component->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'counts' => ['counts', ['billing_without_bill' => 999]],
    'nested count' => ['counts.billing_without_bill', 999],
    'scan time' => ['lastScanAt', 'Forged scan'],
]);

it('hides summary failures without showing a healthy report or scan timestamp', function (string $type) {
    $exception = ($this->failure)($type);
    $this->partialMock(DataHealthService::class, function ($mock) use ($exception) {
        $mock->shouldReceive('summary')->once()->andThrow($exception);
        $mock->shouldNotReceive('findings');
    });
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->assertSet('counts', [])->assertSet('lastScanAt', null)
        ->assertSeeText('Unable to check data health. Please try again or contact support.')
        ->assertDontSeeText('No issues found')->assertDontSeeText('No findings for this check.')
        ->assertDontSeeText('private-health-detail')->assertDontSeeText('secret_column')
        ->assertDontSeeText('private-binding')->assertDontSeeText('SQLSTATE');
})->with(['query', 'runtime']);

it('clears stale scan metadata after refresh fails and can recover on retry', function () {
    $exception = ($this->failure)('runtime');
    $counts = $this->zeroCounts;
    $this->partialMock(DataHealthService::class, function ($mock) use ($exception, $counts) {
        $mock->shouldReceive('summary')->once()->ordered()->andReturn($counts);
        $mock->shouldReceive('summary')->once()->ordered()->andThrow($exception);
        $mock->shouldReceive('summary')->once()->ordered()->andReturn($counts);
    });
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->assertSet('lastScanAt', fn ($value) => is_string($value))
        ->call('refreshReport')->assertSet('lastScanAt', null)->assertSet('counts', [])
        ->assertDontSeeText('No issues found')
        ->call('refreshReport')->assertSet('errorMessage', null)->assertSet('counts', $counts)
        ->assertSet('lastScanAt', fn ($value) => is_string($value))->assertSeeText('No issues found');
});

it('hides findings failures without disclosing raw errors or presenting a false healthy report', function (string $type) {
    $exception = ($this->failure)($type);
    $counts = $this->zeroCounts;
    $this->partialMock(DataHealthService::class, function ($mock) use ($exception, $counts) {
        $mock->shouldReceive('summary')->once()->andReturn($counts);
        $mock->shouldReceive('findings')->once()->andThrow($exception);
    });
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')
        ->assertSeeText('Unable to load findings. Please try again or contact support.')
        ->assertViewHas('findings', null)
        ->assertDontSeeText('private-health-detail')->assertDontSeeText('secret_column')
        ->assertDontSeeText('private-binding')->assertDontSeeText('SQLSTATE')
        ->assertDontSeeText('No findings for this check.')
        ->assertDontSeeText('No issues found in the checks below.');
})->with(['query', 'runtime']);

it('never mutates application domain tables during route rendering refresh paging and check switching', function () {
    ($this->createMissingBills)(26);
    $this->actingAs($this->admin);
    $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), [
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations',
    ]));
    // Some infrastructure tables have no id; they are not part of the domain snapshot.
    $tables = array_values(array_filter($tables, fn ($table) => Schema::hasColumn($table, 'id')));
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($table) => [
        $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ])->all();
    $before = $snapshot();
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+"?([a-z_]+)"?/i', $query->sql, $match)
            && $match[1] !== 'sessions') {
            $mutations[] = $query->sql;
        }
    });
    $this->get(route('admin.reports.data-health'))->assertOk();
    Livewire::test('admin.reports.data-health')->call('refreshReport')->call('gotoPage', 2)
        ->set('perPage', 50)->set('check', 'bill_reading_mismatch')->call('$refresh');
    expect($mutations)->toBe([])->and($snapshot())->toBe($before);
});

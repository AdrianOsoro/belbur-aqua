<?php

use App\Health\Check;
use App\Health\Checks\Issues\MissingPhoneNumber;
use App\Health\DataHealthScanner;
use App\Jobs\RunDataHealthScan;
use App\Models\Customer;
use App\Models\DataHealthAcknowledgement;
use App\Models\DataHealthFinding;
use App\Models\DataHealthResult;
use App\Models\DataHealthRun;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ServiceFee;
use App\Models\User;
use App\Queries\DataHealthReport;
use App\Support\AdminNavigation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    // A data issue (no phone, connection without a meter) and nothing else.
    $this->customer = Customer::create(['customer_number' => 'WS-1', 'name' => 'Workspace Customer', 'status' => 'ACTIVE']);
    $this->connection = $this->customer->connections()->create(['connection_number' => 'WS-CON-1', 'status' => 'ACTIVE']);
    $this->scan = fn (): DataHealthRun => app(DataHealthScanner::class)->run(app(DataHealthScanner::class)->request());
});

it('redirects guests and forbids anyone but an active administrator', function (?string $role, bool $active) {
    if ($role === null) {
        $this->get(route('admin.reports.data-health'))->assertRedirect(route('login'));

        return;
    }
    $this->actingAs(User::factory()->create(['role' => $role, 'active' => $active]))
        ->get(route('admin.reports.data-health'))->assertForbidden();
})->with([
    'guest' => [null, true],
    'meter agent' => ['METER_AGENT', true],
    'inactive admin' => ['ADMIN', false],
]);

it('rechecks authorization on every Livewire action', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.reports.data-health');
    $this->admin->update(['role' => 'METER_AGENT']);

    $page->call('rescan')->assertForbidden();
});

it('drops what was solved and adds what is new without waiting for the next scan', function () {
    $run = ($this->scan)();
    $this->actingAs($this->admin);
    $this->travel(5)->minutes();
    $this->customer->update(['phone' => '0712345678']);
    $second = Customer::create(['customer_number' => 'WS-2', 'name' => 'Second Customer', 'status' => 'ACTIVE']);
    $kept = fn () => DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', 'active_connection_without_meter')->sole();
    $before = $kept();

    Livewire::test('admin.reports.data-health')->call('selectCheck', 'missing_phone')->assertSee('WS-2')->assertDontSee('WS-1');
    expect(DataHealthRun::count())->toBe(1)
        ->and(app(DataHealthReport::class)->summary()['checks']['missing_phone'])->toMatchArray(['open' => 1, 'new' => 1])
        ->and($kept()->is($before))->toBeTrue();

    // The overview and the menu too, at most a minute later.
    $second->update(['phone' => '0712345679']);
    $this->travel(61)->seconds();
    expect(app(DataHealthReport::class)->summary()['checks']['missing_phone']['open'])->toBe(0);
});

it('explains that nothing has run yet', function () {
    $this->actingAs($this->admin)->get(route('admin.reports.data-health'))
        ->assertOk()->assertSeeText('No checks have run yet')->assertSeeText('Re-run checks');
});

it('shows the stored scan: issues to look at, guidance, and passing integrity folded away', function () {
    ($this->scan)();
    $this->actingAs($this->admin);

    Livewire::test('admin.reports.data-health')
        ->assertSee('to look at')
        // No tariff exists, which is urgent, so it is the check shown first.
        ->assertSeeInOrder(['to look at', 'Months without a tariff', 'Active connections without meters'])
        ->call('selectCheck', 'active_connection_without_meter')
        ->assertSee('Customers without a phone number')
        ->assertSee('What to do:')
        ->assertSee('WS-CON-1')
        ->assertSee('All 16 integrity checks passed')
        ->assertDontSee('system integrity problem');
});

it('puts a failing integrity check first, with a banner and export', function () {
    $fee = ServiceFee::create(['connection_id' => $this->connection->id, 'standard_fee' => '100.00', 'piping_fee' => '0.00', 'assessed_at' => '2026-01-01', 'created_by' => $this->admin->id]);
    $payment = Payment::create(['payment_number' => 'WS-PAY', 'customer_id' => $this->customer->id, 'amount' => '150.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);
    PaymentAllocation::create(['payment_id' => $payment->id, 'service_fee_id' => $fee->id, 'amount' => '150.00']);
    ($this->scan)();
    $this->actingAs($this->admin);

    $page = Livewire::test('admin.reports.data-health')
        ->assertSee('1 system integrity problem found')
        ->assertSee('Overallocated new-service fees')
        ->assertSee('Software fault')
        ->assertDontSee('Mark as OK');

    $page->call('export')->assertFileDownloaded('data-health-service_fee_overallocated-'.DataHealthRun::latestFinished()->finished_at->format('Ymd-Hi').'.csv');
});

it('remembers when a finding was first seen and counts only new ones as new', function () {
    $first = ($this->scan)();
    $this->travel(1)->day();
    $second = ($this->scan)();

    $finding = fn (DataHealthRun $run) => DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', 'missing_phone')->sole();
    expect($finding($second)->first_seen_at->equalTo($finding($first)->first_seen_at))->toBeTrue()
        ->and(DataHealthResult::query()->where('run_id', $second->id)->where('check_key', 'missing_phone')->value('new_count'))->toBe(0)
        ->and(DataHealthResult::query()->where('run_id', $first->id)->where('check_key', 'missing_phone')->value('new_count'))->toBe(1);
});

it('lets an administrator mark a data issue as OK, keeps the decision across scans, and can undo it', function () {
    ($this->scan)();
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.reports.data-health')->call('selectCheck', 'active_connection_without_meter')
        ->call('startAcknowledging', (string) $this->connection->id)
        ->call('acknowledge')->assertHasErrors('reason')
        ->set('reason', 'Meter on order, due 20 Nov')->call('acknowledge')->assertHasNoErrors()
        ->assertSee('Nothing to look at here.');

    expect(DataHealthAcknowledgement::query()->sole())
        ->check_key->toBe('active_connection_without_meter')->record_id->toBe((string) $this->connection->id)->acknowledged_by->toBe($this->admin->id);

    ($this->scan)();
    $page->call('$refresh')->assertSee('Nothing to look at here.')
        ->set('showAcknowledged', true)->assertSee('Meter on order, due 20 Nov')
        ->call('unacknowledge', (string) $this->connection->id)
        ->set('showAcknowledged', false)->assertSee('WS-CON-1');
    expect(DataHealthAcknowledgement::count())->toBe(0);
});

it('says when nothing needs attention, and keeps what was marked as OK within reach', function () {
    ($this->scan)();
    $run = DataHealthRun::latestFinished();
    foreach (DataHealthFinding::query()->where('run_id', $run->id)->get() as $finding) {
        DataHealthAcknowledgement::query()->create(['check_key' => $finding->check_key, 'record_id' => $finding->record_id, 'reason' => 'Known', 'acknowledged_by' => $this->admin->id]);
    }
    $this->actingAs($this->admin);

    Livewire::test('admin.reports.data-health')
        ->assertSee('Nothing needs your attention.')
        ->assertSee('Anything found was already marked as OK.')->assertDontSee('Every check passed.')
        ->assertDontSee('What to do:')
        ->assertSee('1 marked as OK')
        ->call('selectCheck', 'missing_phone')->set('showAcknowledged', true)->assertSee('Known');
});

it('refuses to mark an integrity finding as OK', function () {
    ($this->scan)();
    $this->actingAs($this->admin);

    Livewire::test('admin.reports.data-health')->call('selectCheck', 'bill_status_mismatch')
        ->set('acknowledging', '1')->set('reason', 'Looks fine')->call('acknowledge')->assertForbidden();
    expect(DataHealthAcknowledgement::count())->toBe(0);
});

it('queues one scan on request and reports when it finishes', function () {
    Queue::fake();
    $this->actingAs($this->admin);

    $page = Livewire::test('admin.reports.data-health')->call('rescan')->assertSee('Checks queued');
    $page->call('rescan');
    $run = DataHealthRun::query()->sole();
    Queue::assertPushed(RunDataHealthScan::class, 1);
    expect($run->status)->toBe('QUEUED')->and($run->requested_by)->toBe($this->admin->id);

    (new RunDataHealthScan($run->id))->handle(app(DataHealthScanner::class));
    $page->call('checkScan')->assertDispatched('toast')->assertSet('scanId', null)->assertSee('to look at');
});

it('records a check that fails as failed, and still runs the others', function () {
    app()->bind(MissingPhoneNumber::class, fn () => new class extends Check
    {
        public function key(): string
        {
            return 'missing_phone';
        }

        public function label(): string
        {
            return 'Customers without a phone number';
        }

        public function description(): string
        {
            return 'x';
        }

        public function guidance(): string
        {
            return 'x';
        }

        public function query(): Builder
        {
            throw new RuntimeException('private failure detail');
        }
    });

    $run = ($this->scan)();

    expect(DataHealthResult::query()->where('run_id', $run->id)->where('check_key', 'missing_phone')->value('error'))->toBe('This check could not run.')
        ->and(DataHealthResult::query()->where('run_id', $run->id)->where('check_key', 'active_connection_without_meter')->value('finding_count'))->toBe(1);
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->assertSee('Could not run')->assertDontSee('private failure detail');
});

it('replaces an abandoned scan and keeps a bounded history', function () {
    config(['data-health.keep_scans' => 2]);
    $stale = DataHealthRun::query()->create(['status' => 'RUNNING']);
    DataHealthRun::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(2)]);

    foreach (range(1, 3) as $_) {
        ($this->scan)();
    }

    expect($stale->fresh())->toBeNull()
        ->and(DataHealthRun::query()->where('status', 'FINISHED')->count())->toBe(2);
});

it('keeps data issues off the overview and counts the urgent ones on the Data health menu item', function () {
    ($this->scan)();
    $summary = app(DataHealthReport::class)->summary();

    // (The administrators asked for a shorter overview: system and data notices live on their own pages.)
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertDontSee('Open data health');
    expect(AdminNavigation::routeCounts()['admin.reports.data-health'] ?? 0)->toBe($summary['integrityFailures'] + $summary['urgentIssues']);
});

it('runs from the console command used by the nightly schedule', function () {
    $this->artisan('data-health:scan')->assertSuccessful();

    expect(DataHealthRun::query()->sole()->status)->toBe('FINISHED');
});

it('queues again a scan whose job was lost, but not one still waiting in the queue', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    $lost = DataHealthRun::query()->create(['status' => DataHealthRun::QUEUED]);
    $this->travel(31)->minutes();

    // A scan job still in the queue (behind a long import): the waiting run is left alone.
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"App\\\\Jobs\\\\RunDataHealthScan"}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
    $this->artisan('sms:recover')->assertSuccessful();
    Queue::assertNotPushed(RunDataHealthScan::class);

    // No scan job anywhere: its job was lost, so it is queued again, once.
    DB::table('jobs')->delete();
    $this->artisan('sms:recover')->expectsOutputToContain('scans and imports: 1')->assertSuccessful();
    $this->artisan('sms:recover')->assertSuccessful();
    Queue::assertPushed(RunDataHealthScan::class, fn ($job) => $job->runId === $lost->id);
    Queue::assertPushed(RunDataHealthScan::class, 1);
});

it('warns when the nightly check has not run for more than a day and a half', function () {
    $run = ($this->scan)();
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.data-health')->assertSee('runs again tonight at 02:00')->assertDontSee('The nightly check has not run');

    $run->forceFill(['finished_at' => now()->subDays(9), 'started_at' => now()->subDays(9)])->save();
    Livewire::test('admin.reports.data-health')
        ->assertDontSee('runs again tonight')
        ->assertSee('The nightly check has not run since')->assertDontSee('runs again tonight');
});

it('says a check\'s list was not kept, instead of claiming everything was marked as OK', function () {
    $run = ($this->scan)();
    $this->actingAs($this->admin);
    $page = Livewire::test('admin.reports.data-health');
    DataHealthFinding::query()->where('run_id', $run->id)->where('check_key', 'active_connection_without_meter')->delete();

    $page->call('selectCheck', 'active_connection_without_meter')
        ->assertSee('The details of this check are not available.')
        ->assertDontSee('Everything this check found has been marked as OK');
});

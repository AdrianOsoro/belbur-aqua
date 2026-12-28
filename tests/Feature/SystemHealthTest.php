<?php

use App\Jobs\QueueHeartbeat;
use App\Models\BackupReport;
use App\Models\ErrorReport;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\TodayChecklist;
use App\Sms\SmsGateway;
use App\Support\AdminNavigation;
use App\Support\SystemHealth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

// Knowing when something breaks: server errors, failed tasks, a stopped worker or scheduler, and alert texts.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.daily_limit' => 0, 'sms.test_mode' => false, 'monitoring.expected' => false, 'monitoring.alert_phones' => '']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->gateway = new class implements SmsGateway
    {
        public array $sent = [];

        public function send(string $phone, string $message): array
        {
            $this->sent[] = [$phone, $message];

            return ['status' => 'SENT', 'provider_message_id' => 'AT-'.count($this->sent)];
        }

        public function balance(): ?string
        {
            return null;
        }
    };
    app()->instance(SmsGateway::class, $this->gateway);
    $this->failJob = fn () => DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\SendSms', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => []]),
        'exception' => "RuntimeException: Network unreachable\n#0 stack", 'failed_at' => now()]);
});

it('records each kind of server error once, counting repeats, and brings back a fixed one when it happens again', function () {
    $error = fn () => new RuntimeException('Something broke');
    foreach (range(1, 3) as $i) {
        SystemHealth::record($error());
    }
    expect(ErrorReport::count())->toBe(1)->and(ErrorReport::first()->occurrences)->toBe(3);

    ErrorReport::query()->update(['resolved_at' => now()]);
    expect(SystemHealth::problems())->toBe([]);
    SystemHealth::record($error());
    expect(ErrorReport::first()->resolved_at)->toBeNull()->and(SystemHealth::problems())->toHaveKey('errors');
});

it('records errors thrown while handling a page', function () {
    Route::get('/__boom', fn () => throw new LogicException('Page exploded'))->middleware('web');
    $this->actingAs($this->admin)->get('/__boom')->assertServerError();

    expect(ErrorReport::query()->where('message', 'Page exploded')->value('url'))->toBe('GET /__boom');
});

it('leaves the secret of a private link out of a recorded error', function () {
    Route::get('/__boom/{token}/pdf', fn () => throw new LogicException('Link exploded'))->middleware('web');
    $this->get('/__boom/s3cret-value/pdf')->assertServerError();

    expect(ErrorReport::query()->where('message', 'Link exploded')->value('url'))->toBe('GET /__boom/{token}/pdf');
});

it('reports failed background tasks, and a stopped queue worker or scheduler on the server', function () {
    ($this->failJob)();
    expect(SystemHealth::problems())->toHaveKey('failed-jobs')->not->toHaveKey('queue');

    config(['monitoring.expected' => true]);
    expect(SystemHealth::problems())->toHaveKeys(['queue', 'scheduler']);

    SystemHealth::beat('scheduler');
    (new QueueHeartbeat)->handle();
    expect(SystemHealth::problems())->not->toHaveKeys(['queue', 'scheduler']);

    $this->travel(20)->minutes();
    expect(SystemHealth::problems()['queue'])->toContain('has not run since 20 Nov 09:00');
});

it('texts the alert phones once a day for the same problems, without the queue', function () {
    config(['monitoring.alert_phones' => '0712 345 678, 0722000001', 'queue.default' => 'database']);
    ($this->failJob)();

    Artisan::call('system:alert');
    Artisan::call('system:alert');
    expect($this->gateway->sent)->toHaveCount(2)
        ->and($this->gateway->sent[0][0])->toBe('+254712345678')
        ->and($this->gateway->sent[0][1])->toContain('background task failed')
        ->and(SmsMessage::query()->where('kind', 'system_alert')->whereNull('customer_id')->where('status', 'SENT')->count())->toBe(2);

    // A new problem the same day texts again.
    SystemHealth::record(new RuntimeException('New trouble'));
    Artisan::call('system:alert');
    expect($this->gateway->sent)->toHaveCount(4);
});

it('sends nothing when all is well', function () {
    config(['monitoring.alert_phones' => '0712345678']);
    Artisan::call('system:alert');
    expect($this->gateway->sent)->toBe([]);
});

it('counts problems on the System health menu item and shows them on its page, and lets an admin deal with them', function () {
    ($this->failJob)();
    SystemHealth::record(new RuntimeException('Disk full'));
    $this->actingAs($this->admin);

    // Kept off the overview's Today list (administrators, 19 Nov 2026); the menu counts them instead.
    $this->get(route('dashboard'))->assertOk()->assertDontSee('background task failed')->assertDontSee('server error');
    expect(AdminNavigation::routeCounts()['admin.system.index'] ?? 0)->toBe(count(SystemHealth::problems()))->toBeGreaterThan(0);
    $page = Livewire::test('admin.system.system-health')->assertSee('Disk full')->assertSee('Send Sms');

    $page->call('markAllFixed');
    expect(ErrorReport::whereNull('resolved_at')->count())->toBe(0);

    $uuid = DB::table('failed_jobs')->value('uuid');
    $page->call('forget', $uuid);
    expect(DB::table('failed_jobs')->count())->toBe(0);
});

it('keeps the System health page for administrators', function () {
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]))->get(route('admin.system.index'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.system.index'))->assertOk();
});

it('sends an administrator without two-factor sign-in to Security settings first, when required', function () {
    config(['auth.admin_two_factor' => true]);
    $this->actingAs($this->admin);

    $this->get(route('admin.customers.index'))->assertRedirect(route('security.edit'));
    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));

    $this->admin->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $this->get(route('admin.customers.index'))->assertOk();
});

it('does not ask meter agents for two-factor sign-in, or anyone when not required', function () {
    config(['auth.admin_two_factor' => true]);
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]))->get(route('readings.record'))->assertOk();

    config(['auth.admin_two_factor' => false]);
    $this->actingAs($this->admin)->get(route('admin.customers.index'))->assertOk();
});

it('removes two-factor sign-in for a lost phone from the server', function () {
    $this->admin->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();

    $this->artisan('staff:reset-two-factor', ['email' => $this->admin->email])->assertSuccessful();
    expect($this->admin->fresh()->two_factor_confirmed_at)->toBeNull();
    $this->artisan('staff:reset-two-factor', ['email' => 'nobody@example.test'])->assertFailed();
});

it('texts the alert phones about a failed backup, and lists it once for today', function () {
    config(['backup.expected' => true]);
    BackupReport::query()->create(['kind' => 'BACKUP', 'status' => 'FAILED', 'source' => 'test', 'started_at' => now()->subHour(), 'finished_at' => now()->subHour(), 'detail' => 'Disk full']);

    expect(SystemHealth::problems())->toHaveKeys(['backup', 'restore-check'])->and(SystemHealth::problems()['backup'])->toContain('Disk full');
    $keys = collect(app(TodayChecklist::class)->items())->pluck('key');
    expect($keys)->toContain('backup')->not->toContain('system-backup');
});

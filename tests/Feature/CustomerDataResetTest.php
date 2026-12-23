<?php

use App\Imports\Customers\CustomerDataReset;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use App\Mpesa\MpesaPayments;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670', 'sms.bill_review' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true, 'email' => 'admin@example.test']);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Standard', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = function (string $number, string $name, string $phone): Customer {
        $customer = Customer::create(['customer_number' => $number, 'name' => $name, 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin); // 1,200.00

        return $customer;
    };
    // A month of real use: bills and their texts, a payment and its receipt, a statement import.
    $this->jane = ($this->customer)('10101', 'Jane Wanjiku', '0712345678');
    $this->peter = ($this->customer)('10102', 'Peter Kiprono', '0722000111');
    app(PaymentService::class)->recordAndAllocate($this->jane, null, '500.00', 'MPESA', now(), $this->admin, 'UGA11AA1A1');
    $path = (string) tempnam(sys_get_temp_dir(), 'kcb-');
    file_put_contents($path, implode("\n", [
        'Transaction Date,Value Date,Transaction Details,Bank Reference,Money Out,Money In,Ledger Balance',
        '01/11/2026 08:15:00,01/11/2026,MPS 254722000111 UGB82AX6B1 PETER KIPRONO 8104670,FT26305ABC,,"1,200.00","5,200.00"',
    ])."\n");
    app(MpesaPayments::class)->stageStatement(new UploadedFile($path, 'kcb.csv', 'text/csv', null, true), $this->admin);
    SmsMessage::query()->where('kind', 'bill_issued')->limit(1)->update(['status' => SmsMessage::SENT, 'sent_at' => now()]);
    SmsMessage::query()->where('kind', 'bill_issued')->where('status', '!=', SmsMessage::SENT)->update(['status' => SmsMessage::HELD]);
    DB::table('work_orders')->insert(['type' => 'MAINTENANCE', 'status' => 'OPEN', 'priority' => 'NORMAL', 'title' => 'Service the pump', 'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('ledger_seal_days')->insert(['sealed_on' => '2026-11-19', 'root' => str_repeat('a', 64), 'fingerprint' => 'abcd', 'changes' => '{}', 'findings' => '[]', 'records' => 3, 'chain_ok' => true, 'created_at' => now()]);
    DB::table('cache')->insert([['key' => 'belbur-aqua-cache-lw_computed.abc.stats', 'value' => 's:1:"x";', 'expiration' => time() + 300], ['key' => 'belbur-aqua-cache-illuminate:queue:restart', 'value' => 'i:1;', 'expiration' => time() + 300]]);
});

it('only shows what it would clear without --force', function () {
    $this->artisan('customers:reset', ['--by' => 'admin@example.test'])
        ->expectsOutputToContain('Dry run: nothing changed')
        ->assertSuccessful();

    expect(Customer::query()->count())->toBe(2)->and(Bill::query()->count())->toBe(2);
});

it('clears the customers and everything about them, and keeps staff, settings and the texts sent', function () {
    $sent = SmsMessage::query()->where('status', SmsMessage::SENT)->count();
    $zones = Zone::query()->count();
    // (So the test proves something: the month left rows in the tables that matter.)
    expect(array_keys(app(CustomerDataReset::class)->plan()))->toContain('customers', 'connections', 'meters', 'meter_readings', 'bills',
        'payments', 'payment_allocations', 'mpesa_transactions', 'mpesa_imports', 'ledger_seal_days', 'sms_messages (not sent yet, marked skipped)');

    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true])->assertSuccessful();

    foreach (CustomerDataReset::CLEARED as $table) {
        expect(DB::table($table)->when($table === 'work_orders', fn ($q) => $q->whereNotNull('customer_id'))->count())->toBe(0, $table);
    }
    expect(User::query()->count())->toBe(2)
        ->and(TariffSchedule::query()->count())->toBe(1)
        ->and(Zone::query()->count())->toBe($zones)
        // Plant work, with no customer, stays.
        ->and(DB::table('work_orders')->where('title', 'Service the pump')->exists())->toBeTrue()
        // The record of what customers were told stays; none still waiting can go out.
        ->and(SmsMessage::query()->where('status', SmsMessage::SENT)->count())->toBe($sent)
        ->and(SmsMessage::query()->whereNotNull('customer_id')->count())->toBe(0)
        ->and(SmsMessage::query()->whereIn('status', [SmsMessage::HELD, SmsMessage::QUEUED, SmsMessage::PAUSED, SmsMessage::LOGGED])->count())->toBe(0)
        ->and(SmsMessage::query()->where('error', CustomerDataReset::SKIPPED_NOTE)->where('skip_reason', 'other')->count())->toBeGreaterThan(0)
        // Cached dashboard figures go; the queue's restart signal does not.
        ->and(DB::table('cache')->where('key', 'like', '%lw_computed.%')->count())->toBe(0)
        ->and(DB::table('cache')->where('key', 'like', '%queue:restart')->count())->toBe(1);
    $log = DB::table('activity_log')->where('action', 'customer data reset')->sole();
    expect($log->actor_id)->toBe($this->admin->id)->and($log->description)->toContain('2 customers');
});

it('lets the same customers be added again, and texts their new bills', function () {
    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true])->assertSuccessful();

    $jane = ($this->customer)('10101', 'Jane Wanjiku', '0712345678');

    // IDs carry on, so the new bill is not taken for the old one already texted ("bill:<id>").
    expect(SmsMessage::query()->where('kind', 'bill_issued')->where('customer_id', $jane->id)->whereIn('status', [SmsMessage::QUEUED, SmsMessage::SENT, SmsMessage::LOGGED])->count())->toBe(1);
});

it('in production, wants the typed confirmation and a backup from the last hour', function () {
    $this->app->detectEnvironment(fn () => 'production');

    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true, '--confirm' => 'yes'])
        ->expectsOutputToContain('RESET 2 CUSTOMERS')->assertFailed();
    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true, '--confirm' => 'RESET 2 CUSTOMERS'])
        ->expectsOutputToContain('no backup finished in the last 60 minutes')->assertFailed();
    DB::table('backup_reports')->insert(['kind' => 'BACKUP', 'status' => 'OK', 'source' => 'belbur-backup.sh', 'started_at' => now()->subHours(3), 'finished_at' => now()->subHours(3), 'location' => 's3://b/old.dump', 'created_at' => now()]);
    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true, '--confirm' => 'RESET 2 CUSTOMERS'])->assertFailed();
    expect(Customer::query()->count())->toBe(2);

    DB::table('backup_reports')->insert(['kind' => 'BACKUP', 'status' => 'OK', 'source' => 'belbur-backup.sh', 'started_at' => now()->subMinutes(10), 'finished_at' => now()->subMinutes(9), 'location' => 's3://b/new.dump', 'created_at' => now()]);
    $this->artisan('customers:reset', ['--by' => 'admin@example.test', '--force' => true, '--confirm' => 'RESET 2 CUSTOMERS'])
        ->expectsOutputToContain('s3://b/new.dump')->assertSuccessful();
    expect(Customer::query()->count())->toBe(0);
});

it('refuses without an active administrator', function () {
    $this->artisan('customers:reset', ['--force' => true])->assertFailed();
    $this->artisan('customers:reset', ['--by' => $this->agent->email, '--force' => true])->assertFailed();

    expect(Customer::query()->count())->toBe(2);
});

it('knows every table that points at the customer data', function () {
    // A new table linked to a cleared one must be put on CLEARED or KEPT, or the reset would fail on it (or
    // leave rows about customers who are gone).
    $cleared = CustomerDataReset::CLEARED;
    $links = collect(DB::select(<<<'SQL'
        select distinct src.relname as source, dst.relname as target
        from pg_constraint c join pg_class src on src.oid = c.conrelid join pg_class dst on dst.oid = c.confrelid
        join pg_namespace n on n.oid = src.relnamespace
        where c.contype = 'f' and n.nspname = current_schema()
        SQL));
    $unknown = $links->filter(fn ($l) => in_array($l->target, $cleared, true) && ! in_array($l->source, [...$cleared, ...CustomerDataReset::KEPT], true))
        ->map(fn ($l) => "{$l->source} → {$l->target}")->values()->all();

    expect($links->count())->toBeGreaterThan(50)->and($unknown)->toBe([]);
    // And every cleared table comes before the tables it points to.
    foreach ($links as $l) {
        if (in_array($l->source, $cleared, true) && in_array($l->target, $cleared, true) && $l->source !== $l->target) {
            expect(array_search($l->source, $cleared, true))->toBeLessThan(array_search($l->target, $cleared, true), "{$l->source} → {$l->target}");
        }
    }
});

<?php

use App\Health\Checks\Integrity\CreditNotApplied;
use App\Health\DataHealthScanner;
use App\Jobs\QueueHeartbeat;
use App\Jobs\SendSms;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Mpesa\DarajaClient;
use App\Queries\CollectionsWorklist;
use App\Services\CollectionAgreementService;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use App\Services\WorkOrderService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use App\Support\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('data-health:scan', function (DataHealthScanner $scanner) {
    $run = $scanner->request();
    if ($run->status !== 'QUEUED') {
        $this->warn('A data health scan is already running.');

        return 1;
    }
    $scanner->run($run);
    $this->info('Data health scan finished: '.$run->results()->sum('finding_count').' findings.');

    return 0;
})->purpose('Run every data health check and store the results for the report');

// Settles unused payment credit against unpaid charges for accounts left unsettled by older
// versions of the app (see the "Credit not applied" integrity check). Lists them unless --apply.
Artisan::command('payments:apply-credit {--apply : Apply the credit; without it, only list the accounts}', function (CreditNotApplied $check, PaymentService $payments) {
    $accounts = DB::query()->fromSub($check->query(), 'f')->orderBy('record_id')->get();
    if ($accounts->isEmpty()) {
        $this->info('Every account already uses its credit.');

        return 0;
    }
    $this->table(['Customer', 'Credit and unpaid'], $accounts->map(fn ($row) => [$row->reference, $row->actual])->all());
    if (! $this->option('apply')) {
        $this->comment('Dry run: nothing changed. Re-run with --apply to settle these accounts oldest charge first.');

        return 0;
    }
    foreach ($accounts as $row) {
        // Same FIFO settlement and audit trail as a new payment; one transaction per customer.
        $payments->applyCustomerCredit(Customer::query()->whereKey($row->customer_id)->firstOrFail());
    }
    $this->info('Settled '.$accounts->count().' '.Str::plural('account', $accounts->count()).'.');

    return 0;
})->purpose('Apply unused payment credit to unpaid charges for accounts that missed it');

// Daily collection messages: one reminder per overdue bill, and a monthly warning to customers who
// meet the disconnection rule (config/billing.php → collections). Messages are only logged until an
// SMS provider is configured (config/sms.php).
Artisan::command('sms:collections', function (CollectionsWorklist $worklist, CustomerNotifications $notify) {
    $warnings = 0;
    $warned = [];
    foreach ($worklist->dueForDisconnection()->get() as $row) {
        $notify->disconnectionWarning(Customer::query()->whereKey($row->id)->firstOrFail(), (string) $row->overdue, CarbonImmutable::parse($row->since)->format('j M Y'));
        // (Only when warnings are on: switched off, these customers had no text at all before the field visit.)
        if (config('sms.send.disconnection_warning', true)) {
            $warned[(int) $row->id] = true;
            $warnings++;
        }
    }
    // A customer due for disconnection gets the warning only: a reminder the same morning for a different
    // amount ("KES 1,480.97 unpaid" beside "KES 1,248.00 overdue") contradicted it.
    $reminders = 0;
    foreach ($worklist->dueForReminder() as $row) {
        $bill = Bill::query()->with('connection:id,customer_id')->whereKey(data_get($row, 'id'))->firstOrFail();
        if (isset($warned[(int) $bill->connection->customer_id])) {
            continue;
        }
        if (config('sms.send.overdue_reminder', true)) {
            $notify->overdueReminder($bill, (string) data_get($row, 'outstanding'));
            $reminders++;
        }
    }
    $this->info("Queued {$reminders} overdue reminders and checked {$warnings} customers due for disconnection.");

    return 0;
})->purpose('Queue overdue reminders and disconnection warnings');

// Payment plans: mark completed or broken plans, and remind customers of instalments due in two days.
// Runs before the collection texts so a broken plan's customer is reminded the same morning.
Artisan::command('collections:review-plans', function (CollectionAgreementService $agreements, CollectionsWorklist $worklist) {
    $result = $agreements->reviewAll();
    $reminded = $agreements->remindUpcoming();
    $this->info("Plans completed: {$result['completed']}, broken: {$result['broken']}. Instalment reminders: {$reminded}.");

    // Jobs for customers who paid or agreed a plan since being sent to the field are closed every morning too.
    $stale = $worklist->cancelStaleDisconnectionJobs();
    $this->info("Field-list disconnections no longer due: {$stale}.");

    // An approved reconnection can stop qualifying (a bill falls due, a charge is added): withdraw it
    // before a crew turns the water on for something the app will then refuse to record.
    if (($reviewer = User::query()->where('role', Staff::ADMIN)->where('active', true)->orderBy('id')->first()) !== null) {
        $this->info('Reconnection approvals withdrawn: '.app(ReconnectionService::class)->withdrawAllIneligible($reviewer).'.');
    }

    return 0;
})->purpose('Review payment plans, remind instalments and tidy disconnection jobs and approvals');

// Customers still due for disconnection some days after their warning go onto the field list. A command of
// its own, after the 09:00 warnings: run before them, a "7 days after the warning" job came on day 8; and the
// plan review must run before the warnings, or a broken plan's customer was warned a day late.
Artisan::command('collections:field-list', function (CollectionsWorklist $worklist) {
    $days = (int) config('billing.collections.auto_field_after_days', 0);
    $system = User::query()->where('role', Staff::ADMIN)->where('active', true)->orderBy('id')->first();
    if ($days > 0 && $system !== null) {
        $sent = 0;
        foreach ($worklist->dueForDisconnection()->get() as $row) {
            // Counted from the warning text; with warning texts switched off, from when the debt became due.
            $from = config('sms.send.disconnection_warning', true) ? ($row->warned_at ?? $row->unreachable_at) : $row->since;
            // By business day, like the warning itself (to the minute, one sent in the evening came a day late).
            $fromDay = $from ? CarbonImmutable::parse((string) $from, (string) config('app.timezone'))->setTimezone(BusinessDate::timezone())->toDateString() : null;
            if ($row->connection_id && $fromDay !== null && $fromDay <= BusinessDate::today()->subDays($days)->toDateString()) {
                $job = app(WorkOrderService::class)->raise('disconnection:'.$row->connection_id, [
                    'type' => 'DISCONNECTION', 'connection_id' => (int) $row->connection_id,
                    'title' => 'Disconnect for arrears ('.($row->warned_at ? 'warned '.CarbonImmutable::parse((string) $row->warned_at, (string) config('app.timezone'))->setTimezone(BusinessDate::timezone())->format('j M') : ($row->unreachable_at ? 'could not be texted a warning: tell them in person' : 'overdue since '.CarbonImmutable::parse($row->since)->format('j M'))).')',
                    'description' => 'Added automatically: KES '.Decimal::format((string) $row->overdue).' overdue since '.CarbonImmutable::parse($row->since)->format('j M Y').'. Record the disconnection once the water is off.',
                ], $system);
                $job->wasRecentlyCreated && $sent++;
            }
        }
        $this->info("Sent to the field list: {$sent}.");
    }

    return 0;
})->purpose('Put customers still due some days after their warning on the field list');

// The account automatic M-Pesa payments are recorded as. It cannot be signed in to (unknown password,
// undeliverable address) and is shown as "M-Pesa (automatic)" on payments and in the activity log.
Artisan::command('mpesa:system-user', function () {
    $user = User::query()->firstOrCreate(['email' => config('mpesa.c2b.system_user_email')], [
        'name' => 'M-Pesa (automatic)', 'role' => Staff::ADMIN, 'active' => true, 'password' => Str::random(64),
    ]);
    $user->forceFill(['email_verified_at' => now()])->saveQuietly();
    $this->info('Automatic payments will be recorded as "'.$user->name.'" ('.$user->email.'). Set MPESA_C2B_AUTO_RECORD=true to turn this on.');

    return 0;
})->purpose('Create the account automatic M-Pesa payments are recorded as');

// Register this server's payment notification URLs with Safaricom (needs the Daraja app credentials).
Artisan::command('mpesa:register-urls', function (DarajaClient $daraja) {
    $token = (string) config('mpesa.c2b.callback_token');
    if (strlen($token) < 32) {
        $this->error('Set MPESA_CALLBACK_TOKEN to a random secret of at least 32 characters first.');

        return 1;
    }
    $confirmation = route('mpesa.c2b.confirmation', ['token' => $token]);
    $validation = route('mpesa.c2b.validation', ['token' => $token]);
    $this->line('Registering '.$confirmation);
    $this->info(json_encode($daraja->registerC2bUrls($confirmation, $validation), JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Register the M-Pesa C2B callback URLs with Safaricom');

Artisan::command('staff:reset-two-factor {email : The staff member\'s sign-in email}', function (string $email) {
    // For a lost phone with no recovery codes: they sign in with their password and set it up again.
    $user = User::query()->where('email', $email)->first();
    if ($user === null) {
        $this->error('No staff member signs in with '.$email.'.');

        return 1;
    }
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $user->passkeys()->delete();
    ActivityLog::record('updated', $user, [], 'Two-factor sign-in and passkeys removed from the server (lost phone).');
    $this->info('Two-factor sign-in and passkeys removed for '.$user->name.'. They must set it up again at their next sign-in.');

    return 0;
})->purpose('Remove a staff member\'s two-factor sign-in and passkeys (lost phone, no recovery codes)');

Artisan::command('system:alert', function () {
    $problems = SystemHealth::problems();
    if ($problems === []) {
        $this->info('Nothing needs attention.');

        return 0;
    }
    $phones = PhoneNumber::list((string) config('monitoring.alert_phones', ''));
    if ($phones === []) {
        $this->warn('Problems found, but no staff phones for system alerts are set (Settings, Text messages).');

        return 0;
    }
    // Once a day for the same problems: a new problem texts again, the same one does not every hour.
    $keys = array_keys($problems);
    sort($keys);
    $batch = BusinessDate::today()->toDateString().':'.substr(md5(implode(',', $keys)), 0, 8);
    $body = Messenger::plain('Belbur Aqua needs attention, see '.route('admin.system.index').' - '.implode(' ', $problems));
    $sent = 0;
    $failed = [];
    foreach ($phones as $phone) {
        try {
            $message = DB::transaction(fn () => SmsMessage::query()->create(['kind' => 'system_alert', 'subject' => 'alert:'.$batch.':'.$phone,
                'phone' => $phone, 'body' => $body, 'status' => SmsMessage::QUEUED]));
        } catch (UniqueConstraintViolationException) {
            continue; // Already texted about these problems today.
        }
        // Sent right here, not through the queue: the queue worker may be the thing that stopped.
        SendSms::dispatchSync($message->id);
        $message->refresh();
        if (in_array($message->status, [SmsMessage::SENT, SmsMessage::UNCONFIRMED], true)) {
            $sent++;

            continue;
        }
        // Not sent (a gateway error, a retry that cannot wait here): free today's slot so the next hourly
        // check tries again, instead of reporting success and staying quiet for the rest of the day.
        SmsMessage::query()->whereKey($message->id)->update([
            'subject' => null, 'status' => $message->status === SmsMessage::QUEUED ? SmsMessage::FAILED : $message->status, 'updated_at' => now(),
        ]);
        $failed[] = $phone.': '.($message->error ?? $message->status);
    }
    $this->info($sent.' alert '.Str::plural('text', $sent).' sent.');
    foreach ($failed as $line) {
        $this->warn('Not sent to '.$line);
    }

    return 0;
})->purpose('Text the staff alert phones when something needs attention (errors, failed tasks, stopped worker)');

// Needs the Laravel scheduler on the server: * * * * * php artisan schedule:run
Schedule::command('data-health:scan')->dailyAt('02:00')->timezone(BusinessDate::timezone())->withoutOverlapping();
// Plans first (a broken plan's customer is reminded the same morning), then the 09:00 texts, then the field
// list (counted from the warning: before the texts, a "7 days after the warning" job came on day 8).
Schedule::command('collections:review-plans')->dailyAt('08:30')->timezone(BusinessDate::timezone())->withoutOverlapping();
Schedule::command('sms:collections')->dailyAt('09:00')->timezone(BusinessDate::timezone())->withoutOverlapping();
Schedule::command('collections:field-list')->dailyAt('09:30')->timezone(BusinessDate::timezone())->withoutOverlapping();

// Knowing when something breaks (App\Support\SystemHealth): heartbeats from the scheduler and the queue
// worker, and a text to the staff alert phones (at most once a day for the same problems).
Schedule::call(fn () => SystemHealth::beat('scheduler'))->everyFiveMinutes()->name('scheduler-heartbeat');
Schedule::job(new QueueHeartbeat)->everyFiveMinutes();
Schedule::command('system:alert')->hourly()->between('7:00', '21:00')->timezone(BusinessDate::timezone())->withoutOverlapping();

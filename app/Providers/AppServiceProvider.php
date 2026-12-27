<?php

namespace App\Providers;

use App\Events\BillIssued;
use App\Events\PaymentRecorded;
use App\Http\Middleware\EnsureUserCan;
use App\Http\Middleware\EnsureUserIsActive;
use App\Imports\Customers\ComparingImportNormalizer;
use App\Imports\Customers\CustomerImportNormalizer;
use App\Imports\Customers\NormalizesImportRows;
use App\Imports\Customers\RustFirstImportNormalizer;
use App\Imports\Customers\RustImportNormalizer;
use App\Models\Customer;
use App\Models\User;
use App\Mpesa\ComparingStatementReader;
use App\Mpesa\ReadsStatements;
use App\Mpesa\RustStatementReader;
use App\Mpesa\StatementReader;
use App\Reactions\CancelStaleDisconnectionJobs;
use App\Reactions\MoveReconnectionOn;
use App\Reactions\TextNewBill;
use App\Reactions\ThankForPayment;
use App\Services\StatementLinks;
use App\Sms\AfricasTalkingGateway;
use App\Sms\LogGateway;
use App\Sms\SmsGateway;
use App\Support\BusinessDate;
use App\Support\Settings;
use App\Support\Staff;
use App\Support\SystemHealth;
use App\Validation\Validator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Customer text messages go through Africa's Talking once credentials are set; until then they are logged.
        $this->app->bind(SmsGateway::class, fn () => config('sms.driver') === 'africastalking' && filled(config('sms.africastalking.api_key'))
            ? new AfricasTalkingGateway(
                (string) config('sms.africastalking.username'), (string) config('sms.africastalking.api_key'),
                config('sms.africastalking.from') ?: null, (bool) config('sms.africastalking.sandbox'),
            )
            : new LogGateway);

        // Import rows are checked in PHP unless the Rust port is switched on (config/customer-imports.php).
        $this->app->bind(RustImportNormalizer::class, fn () => new RustImportNormalizer((string) config('customer-imports.rust_normalizer_binary')));
        $this->app->bind(NormalizesImportRows::class, fn ($app) => match (config('customer-imports.normalizer')) {
            'rust' => $app->make(RustFirstImportNormalizer::class),
            'compare' => $app->make(ComparingImportNormalizer::class),
            default => $app->make(CustomerImportNormalizer::class),
        });

        // Statements are read in PHP unless the Rust port is switched on (config/mpesa.php).
        $this->app->bind(RustStatementReader::class, fn () => new RustStatementReader((string) config('mpesa.statement.rust_binary')));
        $this->app->bind(ReadsStatements::class, fn ($app) => match (config('mpesa.statement.reader')) {
            'rust' => $app->make(RustStatementReader::class),
            'compare' => $app->make(ComparingStatementReader::class),
            default => $app->make(StatementReader::class),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        \Illuminate\Support\Facades\Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new Validator($translator, $data, $rules, $messages, $attributes));

        // Calls from outside services, each counted on its own (routes/web.php).
        // receipt-verify: the public receipt check (a person scanning receipts one by one never comes near it).
        foreach (['webhook-mpesa' => 600, 'webhook-kcb' => 600, 'webhook-sms-inbound' => 120, 'webhook-sms-delivery' => 1200, 'webhook-backup' => 30, 'receipt-verify' => 60] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)->by($name.'|'.$request->ip()));
        }
        // Customers' own statement links (StatementLinkController). Many customers can share one address (a mobile
        // carrier's NAT), so one customer opening theirs counts against the address and their own link, not against the
        // others behind it. An address still gets at most 60 tries a minute in all: a guesser needs about 10^17 of them
        // for an even chance at 62^11 tokens.
        $statementToken = fn (Request $request): string => hash('sha256', (string) $request->route('token'));
        RateLimiter::for('statement-link', fn (Request $request) => [
            Limit::perMinute(60)->by('ip|'.$request->ip()),
            Limit::perMinute(20)->by('ip-token|'.$request->ip().'|'.$statementToken($request)),
        ]);
        // The PDF runs the ledger and Typst: 3 a minute per link, whoever asks (the same PDF is kept for 2 minutes
        // anyway); the overall cap on PDFs made is counted in the controller, for real links only, so guessers cannot
        // use it up.
        RateLimiter::for('statement-link-pdf', fn (Request $request) => [
            Limit::perMinute(60)->by('ip|'.$request->ip()),
            Limit::perMinute(3)->by('token|'.$statementToken($request)),
        ]);

        // Business details, collection rules and message wording changed on Administration → Settings.
        Settings::flushDefaults();
        Settings::apply();
        Queue::before(fn () => Settings::apply());

        Auth::provider('active-eloquent', fn ($app, array $config) => new ActiveUserProvider($app['hash'], $config['model']));

        Livewire::addPersistentMiddleware([
            EnsureUserIsActive::class,
            EnsureUserCan::class,
        ]);

        foreach (array_keys(Staff::ABILITIES) as $ability) {
            Gate::define($ability, fn (User $user): bool => Staff::permits($user, $ability));
        }

        // Last sign-in on the Staff page (password, two-factor and passkey sign-ins all fire Login). A
        // query update with an explicit offset: no activity-log entry, no session-timezone ambiguity.
        // What follows a payment or a new bill, in this order, inside its transaction (App\Reactions; not
        // app/Listeners, whose automatic discovery would not keep the order).
        Event::listen(PaymentRecorded::class, CancelStaleDisconnectionJobs::class);
        Event::listen(PaymentRecorded::class, MoveReconnectionOn::class);
        Event::listen(PaymentRecorded::class, ThankForPayment::class);
        Event::listen(BillIssued::class, TextNewBill::class);
        // A customer's new phone number stops their statement link (StatementLinks::customerUpdated).
        Customer::updated(fn (Customer $customer) => app(StatementLinks::class)->customerUpdated($customer));

        // /up fails when the database, the scheduler or the disk does (SystemHealth::diagnose).
        Event::listen(DiagnosingHealth::class, fn () => SystemHealth::diagnose());

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                User::query()->whereKey($event->user->getKey())->update(['last_login_at' => BusinessDate::instant(now())]);
            }
        });

        /*
         * Development-only SQL performance logging.
         *
         * Never enabled in production.
         */
        if (app()->isLocal()) {
            DB::listen(function ($query) {
                logger()->debug('SQL Query', [
                    'sql' => $query->sql,
                    'time_ms' => $query->time,
                ]);
            });
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}

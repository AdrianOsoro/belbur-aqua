<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserCan;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Auth::provider('active-eloquent', fn ($app, array $config) => new ActiveUserProvider($app['hash'], $config['model']));

        Livewire::addPersistentMiddleware([
            EnsureUserIsActive::class,
            EnsureUserCan::class,
        ]);

        foreach (array_keys(Staff::ABILITIES) as $ability) {
            Gate::define($ability, fn (User $user): bool => Staff::permits($user, $ability));
        }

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

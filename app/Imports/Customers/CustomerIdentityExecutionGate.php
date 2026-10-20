<?php

namespace App\Imports\Customers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CustomerIdentityExecutionGate
{
    public static function available(): bool
    {
        $connection = config('database.default');

        if (PHP_SAPI === 'cli'
            && app()->environment('testing')
            && config('customer-imports.identity_execution_enabled') === true
            && config('database.connections.'.$connection.'.driver') === 'pgsql'
            && config('database.connections.'.$connection.'.database') === 'belbur_aqua_test') {
            return true;
        }

        try {
            return CustomerIdentityLocalEnvironment::configured()
                && app(CustomerIdentityLocalEnvironment::class)->current() !== null;
        } catch (Throwable) {
            return false;
        }
    }

    public static function assertAvailable(): void
    {
        try {
            if (app()->environment('testing')) {
                if (! self::available() || DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
                    throw new AuthorizationException('Customer import is not authorized for this environment.');
                }

                return;
            } elseif (CustomerIdentityLocalEnvironment::configured()) {
                app(CustomerIdentityLocalEnvironment::class)->assertCurrent(DB::connection()->transactionLevel() > 0);

                return;
            }
        } catch (Throwable) {
            // Fail closed without forwarding database errors to the caller.
        }

        throw new AuthorizationException('Customer import is not authorized for this environment.');
    }
}

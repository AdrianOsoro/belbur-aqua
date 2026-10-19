<?php

namespace App\Imports\Customers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class CustomerIdentityExecutionGate
{
    public static function available(): bool
    {
        $connection = config('database.default');

        return PHP_SAPI === 'cli'
            && app()->environment('testing')
            && config('customer-imports.identity_execution_enabled') === true
            && config('database.connections.'.$connection.'.driver') === 'pgsql'
            && config('database.connections.'.$connection.'.database') === 'belbur_aqua_test';
    }

    public static function assertAvailable(): void
    {
        if (! self::available() || DB::selectOne('SELECT current_database() AS name')->name !== 'belbur_aqua_test') {
            throw new AuthorizationException('Stage A.2a identity execution is restricted to explicitly enabled synthetic tests.');
        }
    }
}

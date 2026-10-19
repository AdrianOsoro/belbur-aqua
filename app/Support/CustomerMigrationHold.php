<?php

namespace App\Support;

use App\Models\Customer;
use Illuminate\Validation\ValidationException;

final class CustomerMigrationHold
{
    /** The caller must supply the fresh, persisted customer locked for update. */
    public static function assertClear(Customer $customer): void
    {
        if ($customer->migration_hold) {
            throw ValidationException::withMessages([
                'customer' => 'This customer is on migration hold. Customer-specific service and financial operations are unavailable. Releasing the hold is not available in this phase.',
            ]);
        }
    }
}

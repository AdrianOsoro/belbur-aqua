<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MissingPhoneNumber extends Check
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
        return 'Active customers with no phone number, who cannot be reached about bills or disconnections.';
    }

    public function guidance(): string
    {
        return 'Add the number from the customer\'s page when you next have it.';
    }

    public function query(): Builder
    {
        $query = DB::table('customers as customer')->where('customer.status', 'ACTIVE')
            ->where(fn (Builder $q) => $q->whereNull('customer.phone')->orWhereRaw("TRIM(customer.phone) = ''"));

        return $this->columns($query, 'customer.id', 'customer.customer_number', 'NULL', 'No phone number on file.', "'A phone number'", "'None'");
    }
}

<?php

use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Queries\CustomerDirectory;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    foreach ([['Alpha', '120.50', null], ['Bravo', '10.00', '30.00'], ['Charlie', null, null], ['Delta', '5.25', '5.25']] as [$name, $owed, $paid]) {
        $customer = Customer::factory()->create(['name' => $name.' Customer', 'customer_number' => 'DIR-'.strtoupper($name)]);
        if ($owed !== null) {
            AccountAdjustment::create([
                'customer_id' => $customer->id, 'type' => 'OPENING_BALANCE', 'amount' => $owed,
                'adjustment_date' => '2026-01-01', 'reason' => 'Directory balances', 'created_by' => $this->admin->id,
            ]);
        }
        if ($paid !== null) {
            Payment::create([
                'payment_number' => 'DIR-PAY-'.$customer->id, 'customer_id' => $customer->id,
                'amount' => $paid, 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
            ]);
        }
    }
    $this->expected = ['Alpha Customer' => '120.50', 'Bravo Customer' => '-20.00', 'Charlie Customer' => '0.00', 'Delta Customer' => '0.00'];
});

function directoryBalances(iterable $rows): array
{
    return collect($rows)->mapWithKeys(fn ($row) => [$row->name => Decimal::normalize((string) $row->account_balance)])->all();
}

it('shows the same balances whether the page is sorted by name or by balance', function () {
    $directory = app(CustomerDirectory::class);

    expect(directoryBalances($directory->paginate()->items()))->toBe($this->expected)
        ->and(directoryBalances($directory->paginate(sort: 'BALANCE_HIGH')->items()))
        ->toEqualCanonicalizing($this->expected)
        ->and(array_keys(directoryBalances($directory->paginate(sort: 'BALANCE_HIGH')->items()))[0])->toBe('Alpha Customer')
        ->and(directoryBalances($directory->paginate(balance: 'OWING')->items()))->toBe(['Alpha Customer' => '120.50'])
        ->and(directoryBalances($directory->paginate(balance: 'CREDIT')->items()))->toBe(['Bravo Customer' => '-20.00'])
        ->and(directoryBalances($directory->quickSearch('Customer')))->toBe($this->expected);
});

it('reads balances only for the visible page unless a balance filter or sort needs them all', function () {
    $pageQuery = function (callable $read): string {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return collect(DB::getQueryLog())->pluck('query')->first(fn ($sql) => str_contains($sql, '"customer_directory"') && ! str_contains($sql, 'count(*)'));
        } finally {
            DB::disableQueryLog();
        }
    };
    $directory = app(CustomerDirectory::class);

    expect($pageQuery(fn () => $directory->paginate()))->not->toContain('account_amounts')
        ->and($pageQuery(fn () => $directory->paginate(sort: 'BALANCE_LOW')))->toContain('account_amounts')
        ->and($pageQuery(fn () => $directory->paginate(balance: 'OWING')))->toContain('account_amounts');
});

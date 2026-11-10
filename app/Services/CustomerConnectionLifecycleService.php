<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerConnectionLifecycleService
{
    /** @param array{status: string, name?: string, phone?: string|null, legacy_customer_id?: string|null} $attributes */
    public function saveCustomer(?int $customerId, array $attributes): Customer
    {
        return DB::transaction(function () use ($customerId, $attributes) {
            $customer = $customerId === null
                ? new Customer
                : Customer::query()->lockForUpdate()->findOrFail($customerId);

            if ($attributes['status'] === 'INACTIVE' && $customer->exists
                && $customer->connections()->where('status', 'ACTIVE')->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'This customer still has an active water connection. Disconnect the active service before deactivating the customer account.',
                ]);
            }

            $customer->fill($attributes)->save();

            return $customer;
        });
    }

    public function assertActiveCustomer(Customer $customer): void
    {
        if ($customer->status !== 'ACTIVE') {
            throw ValidationException::withMessages([
                'customer' => 'Activate the customer account before creating or reconnecting water service.',
            ]);
        }
    }

    public function withLockedConnection(Connection $connection, callable $operation): mixed
    {
        return DB::transaction(function () use ($connection, $operation) {
            // Discover ownership from storage, not a caller's stale/modified model.
            $customerId = Connection::query()->findOrFail($connection->id)->customer_id;
            $customer = Customer::query()->lockForUpdate()->findOrFail($customerId);
            $lockedConnection = Connection::query()->lockForUpdate()->findOrFail($connection->id);

            if ($lockedConnection->customer_id !== $customer->id) {
                throw ValidationException::withMessages([
                    'connection' => 'Connection ownership changed. Reload and try again.',
                ]);
            }

            return $operation($lockedConnection, $customer);
        });
    }

    public function validateEffectiveDate(Connection $connection, CarbonInterface $effectiveDate): void
    {
        $date = CarbonImmutable::instance($effectiveDate)->startOfDay();
        $this->validateNotFuture($date, 'effective_date');

        if ($connection->connected_at !== null
            && $date->lt(CarbonImmutable::parse($connection->connected_at)->startOfDay())) {
            throw ValidationException::withMessages([
                'effective_date' => 'The effective date cannot precede the connection date.',
            ]);
        }

        $latestDate = $connection->statusEvents()->max('effective_date');
        if ($latestDate !== null && $date->lt(CarbonImmutable::parse($latestDate)->startOfDay())) {
            throw ValidationException::withMessages([
                'effective_date' => 'The effective date cannot precede the latest connection status event.',
            ]);
        }
    }

    /** @param array{connectedAt: string, zone: string|null, address: string|null, meterNumber: string, initialReading: string|int|float} $attributes */
    public function createConnectionWithMeter(int $customerId, array $attributes, int $createdBy): Connection
    {
        return DB::transaction(function () use ($customerId, $attributes, $createdBy) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customerId);
            CustomerMigrationHold::assertClear($customer);
            $this->assertActiveCustomer($customer);
            $this->validateNotFuture(CarbonImmutable::parse($attributes['connectedAt'])->startOfDay(), 'connectedAt');

            $connection = Connection::create([
                'customer_id' => $customer->id,
                'zone' => filled($attributes['zone']) ? trim($attributes['zone']) : null,
                'address' => filled($attributes['address']) ? trim($attributes['address']) : null,
                'connected_at' => $attributes['connectedAt'],
                'status' => 'ACTIVE',
            ]);
            $meter = Meter::create([
                'meter_number' => trim($attributes['meterNumber']),
                'status' => 'INSTALLED',
            ]);
            MeterInstallation::create([
                'connection_id' => $connection->id,
                'meter_id' => $meter->id,
                'installed_at' => $attributes['connectedAt'],
                'initial_reading' => $attributes['initialReading'],
                'created_by' => $createdBy,
            ]);

            return $connection;
        });
    }

    /**
     * Stage B's only held-customer service creation path. The dedicated executor must set its
     * transaction-local marker after plan, approval, actor, and target checks; native callers
     * continue using createConnectionWithMeter() and cannot bypass the migration hold.
     *
     * @param  array{connection_date:string,meter_number:string,initial_reading:string,connection_status:string,zone:?string,address:?string}  $attributes
     * @return array{connection:Connection,meter:Meter,installation:MeterInstallation}
     */
    public function createImportedHeldConnectionWithMeter(Customer $customer, array $attributes, int $createdBy): array
    {
        if (DB::transactionLevel() < 1
            || DB::selectOne("SELECT current_setting('belbur.customer_service_executor', true) AS marker")->marker !== 'customer-service-execution-v1') {
            throw new AuthorizationException('A controlled service import execution is required.');
        }

        $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
        if (! $customer->migration_hold || $customer->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['customer' => 'Service imports require an active identity that remains on migration hold.']);
        }
        if (! in_array($attributes['connection_status'], ['ACTIVE', 'DISCONNECTED'], true)
            || preg_match('/\\A(?:0|[1-9][0-9]{0,7})\\.[0-9]{4}\\z/', $attributes['initial_reading']) !== 1
            || trim($attributes['meter_number']) !== $attributes['meter_number']
            || $attributes['meter_number'] === '' || mb_strlen($attributes['meter_number']) > 50) {
            throw ValidationException::withMessages(['service' => 'The approved service payload is invalid.']);
        }
        $this->validateNotFuture(CarbonImmutable::parse($attributes['connection_date'])->startOfDay(), 'connection_date');
        $actor = User::query()->whereKey($createdBy)->sharedLock()->firstOrFail();
        if (! $actor->active || $actor->role !== 'ADMIN') {
            throw new AuthorizationException('An active administrator is required to create an imported service.');
        }

        $connection = Connection::query()->create([
            'customer_id' => $customer->id,
            'zone' => filled($attributes['zone']) ? trim($attributes['zone']) : null,
            'address' => filled($attributes['address']) ? trim($attributes['address']) : null,
            'connected_at' => $attributes['connection_date'],
            'status' => $attributes['connection_status'],
        ]);
        $meter = Meter::query()->create(['meter_number' => $attributes['meter_number'], 'status' => 'INSTALLED']);
        $installation = MeterInstallation::query()->create([
            'connection_id' => $connection->id,
            'meter_id' => $meter->id,
            'installed_at' => $attributes['connection_date'],
            'initial_reading' => $attributes['initial_reading'],
            'created_by' => $actor->id,
        ]);

        return ['connection' => $connection, 'meter' => $meter, 'installation' => $installation];
    }

    private function validateNotFuture(CarbonImmutable $date, string $field): void
    {
        if ($date->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages([
                $field => 'Future service dates are not supported. Choose today or an earlier date.',
            ]);
        }
    }
}

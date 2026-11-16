<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\ReconnectionRequest;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerConnectionLifecycleService
{
    /** @param array{status: string, name?: string, phone?: string|null, legacy_customer_id?: string|null} $attributes */
    public function saveCustomer(?int $customerId, array $attributes, User $actor, ?string $expectedVersion = null, bool $refuseTwin = false): Customer
    {
        return DB::transaction(function () use ($customerId, $attributes, $actor, $expectedVersion, $refuseTwin) {
            // Someone already on file with the same name and phone is most likely the same person (a second account
            // made payment search show two). Checked under a lock: two admins adding them at once made two.
            if ($customerId === null && $refuseTwin && filled($attributes['phone'] ?? null)) {
                DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-new-customer'))");
                $digits = substr((string) preg_replace('/\D/', '', (string) $attributes['phone']), -9);
                $twin = Customer::query()->whereRaw("LOWER(REGEXP_REPLACE(TRIM(name), '\\s+', ' ', 'g')) = ?", [mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) ($attributes['name'] ?? ''))))])
                    ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '', 'g'), 9) = ?", [$digits])->first(['customer_number']);
                if ($twin !== null) {
                    throw ValidationException::withMessages(['confirmDuplicate' => $twin->customer_number.' already has this name and phone. Open that customer instead, or tick "Add a new customer anyway".']);
                }
            }
            $customer = $customerId === null
                ? new Customer
                : Customer::query()->lockForUpdate()->findOrFail($customerId);
            Staff::admin($actor);
            // Checked under the lock: two saves at the same moment both passed the form's check, and one was lost.
            if ($expectedVersion !== null && $customer->exists && $customer->updated_at?->toIso8601ZuluString('microsecond') !== $expectedVersion) {
                throw ValidationException::withMessages(['name' => 'Someone else changed this customer since you opened the form. Close it and open Edit details again to see their changes.']);
            }

            // (Also a disconnected one: its last water may still be unbilled, and once inactive it dropped off the
            // missing list, or its final bill landed on an account that cannot take a payment.)
            // Nothing left in the field for them: a reconnection waiting, or an application not installed (their jobs
            // stayed on the list, and a crew could turn on water nobody could record).
            if ($attributes['status'] === 'INACTIVE' && $customer->exists && $customer->status !== 'INACTIVE') {
                if (ReconnectionRequest::query()->where('customer_id', $customer->id)->whereIn('status', ['PENDING', 'APPROVED'])->exists()) {
                    throw ValidationException::withMessages(['status' => 'This customer has a reconnection request open. Cancel it on Reconnections before deactivating the customer.']);
                }
                if ($customer->connections()->where('status', 'PENDING')->exists()) {
                    throw ValidationException::withMessages(['status' => 'This customer has an application not yet installed. Close it (Close connection) before deactivating the customer.']);
                }
            }
            // (Only when deactivating: editing an inactive customer's phone is not refused.)
            if ($attributes['status'] === 'INACTIVE' && $customer->exists && $customer->status !== 'INACTIVE') {
                foreach ($customer->connections()->where('status', 'DISCONNECTED')->get() as $disconnected) {
                    $off = $disconnected->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('effective_date')->orderByDesc('id')->value('effective_date');
                    if ($off === null) {
                        continue;
                    }
                    $offDay = CarbonImmutable::parse((string) $off);
                    $month = $offDay->day === 1 ? $offDay->startOfMonth()->subMonth() : $offDay->startOfMonth();
                    $readBefore = MeterReading::query()->whereHas('meterInstallation', fn ($q) => $q->where('connection_id', $disconnected->id))
                        ->where('reading_purpose', 'BILLING')->whereDate('billing_period', '<', $month->toDateString())->exists();
                    $billed = Bill::query()->where('connection_id', $disconnected->id)->where('status', '!=', BillStatus::Void->value)->whereDate('billing_period', '>=', $month->toDateString())->exists();
                    // Billable as the close path judges it: a reading before, or within the connection's billing (its
                    // first month in the app had no reading before it, and imported connections were all missed).
                    $first = app(BillingService::class)->firstBillableMonth($disconnected);
                    $billable = $readBefore || ($first !== null && $month->toDateString() >= $first->toDateString());
                    if ($billable && ! $billed) {
                        throw ValidationException::withMessages(['status' => $disconnected->connection_number.' had water in '.$month->format('F Y').' before it was disconnected, not billed yet. Close the connection with its final reading (or bill that month) before deactivating the customer.']);
                    }
                }
            }
            if ($attributes['status'] === 'INACTIVE' && $customer->exists
                && $customer->connections()->where('status', 'ACTIVE')->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'This customer still has an active water connection. Disconnect the active service before deactivating the customer account.',
                ]);
            }

            // An inactive customer drops out of the Customers page totals and the dashboard, so a debt (or a credit
            // owed back) would quietly disappear. Settle it first: write it off, or refund the credit.
            // (Credit that only exists because debt was written off is not owed back: it can stay.)

            if ($attributes['status'] === 'INACTIVE' && $customer->exists && $customer->status !== 'INACTIVE'
                && ($balance = app(AccountService::class)->accountBalance($customer)) !== '0.00'
                // (credit none of which is money they paid, only debt written off, can stay)
                && ! (Decimal::compare($balance, '0') < 0 && Decimal::compare(AccountSettlementService::refundableCredit($customer, Decimal::subtract('0', $balance)), '0') === 0)) {
                throw ValidationException::withMessages(['status' => Decimal::compare($balance, '0') > 0
                    ? 'This customer still owes KES '.Decimal::format($balance).'. Collect it, or write it off (More → Write off debt on the customer\'s account), before deactivating.'
                    : 'This customer has KES '.Decimal::format(ltrim($balance, '-')).' in credit. Refund it (More → Refund credit on the customer\'s account) before deactivating.']);
            }

            // Their field jobs end with them: a crew was still asked to replace the meter of an inactive customer
            // whose water is off.
            if ($attributes['status'] === 'INACTIVE' && $customer->exists && $customer->status !== 'INACTIVE') {
                foreach ($customer->connections()->pluck('id') as $connectionId) {
                    // (A reconnection job too: it could never be completed for an inactive customer.)
                    foreach (['METER_FAULT', 'DISCONNECTION', 'RECONNECTION'] as $jobType) {
                        app(WorkOrderService::class)->closeFor((int) $connectionId, $jobType, WorkOrderService::CUSTOMER_DEACTIVATED, $actor, 'CANCELLED');
                    }
                }
            }
            $reactivated = $attributes['status'] === 'ACTIVE' && $customer->exists && $customer->status === 'INACTIVE';
            $customer->fill($attributes)->save();
            // Back again: a meter fault cancelled only because they were deactivated is open again (the meter was never
            // fixed; a later change of owner left it behind and the broken meter went back into stock).
            if ($reactivated) {
                WorkOrder::query()->where('customer_id', $customer->id)->where('type', 'METER_FAULT')->where('status', 'CANCELLED')
                    ->where('outcome', WorkOrderService::CUSTOMER_DEACTIVATED)->get()
                    ->each(function (WorkOrder $job) {
                        $connection = Connection::query()->find($job->connection_id);
                        $current = $connection?->meterInstallations()->whereNull('removed_at')->first();
                        if ($connection === null || $connection->status === 'CLOSED' || $current === null || $current->created_at->greaterThan($job->completed_at)
                            || WorkOrder::query()->open()->where('type', 'METER_FAULT')->where('connection_id', $connection->id)->exists()) {
                            return;
                        }
                        $job->update(['status' => 'OPEN', 'outcome' => null, 'completed_at' => null, 'completed_by' => null]);
                        ActivityLog::record('reopened', $job, [], $job->number().' reopened: customer reactivated');
                    });
            }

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

    /** @param  bool  $historical  recorded from before go-live (the import), whose past dates are real */
    public function validateEffectiveDate(Connection $connection, CarbonInterface $effectiveDate, bool $historical = false): void
    {
        $date = CarbonImmutable::instance($effectiveDate)->startOfDay();
        $this->validateNotFuture($date, 'effective_date');
        // (Nor a year typed wrong: a disconnection dated 2016 for 2026 took the months before it off the reading
        // lists, and their water could no longer be billed.)
        if (! $historical && BusinessDate::isLongAgo($date)) {
            throw ValidationException::withMessages(['effective_date' => 'The date '.BusinessDate::LONG_AGO_MESSAGE]);
        }

        if ($connection->connected_at !== null
            && $date->lt(CarbonImmutable::parse($connection->connected_at)->startOfDay())) {
            throw ValidationException::withMessages([
                'effective_date' => 'The effective date cannot precede the connection date.',
            ]);
        }

        $latestDate = $connection->statusEvents()->max('effective_date');
        if ($latestDate !== null && $date->lt(CarbonImmutable::parse($latestDate)->startOfDay())) {
            throw ValidationException::withMessages([
                'effective_date' => 'The connection last changed on '.CarbonImmutable::parse($latestDate)->format('j M Y').' (water turned on or off): this date cannot be earlier.',
            ]);
        }
    }

    /**
     * $historical: a connection recorded from before go-live (the import), dated in months that may be closed.
     * initialReadingOn: the date an imported opening reading was read (the import file's OpeningReadingDate).
     *
     * @param  array{connectedAt: string, zone: string|null, address: string|null, meterNumber: string, initialReading: string|int|float, initialReadingOn?: string|null}  $attributes
     */
    public function createConnectionWithMeter(int $customerId, array $attributes, User $actor, bool $historical = false): Connection
    {
        return DB::transaction(function () use ($customerId, $attributes, $actor, $historical) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customerId);
            $actor = Staff::admin($actor);
            $this->assertActiveCustomer($customer);
            $this->validateNotFuture(CarbonImmutable::parse($attributes['connectedAt'])->startOfDay(), 'connectedAt');
            // (Added by staff: not dated years back by a typed year. The import's connections are, rightly.)
            if (! $historical && BusinessDate::isLongAgo(CarbonImmutable::parse($attributes['connectedAt']))) {
                throw ValidationException::withMessages(['connectedAt' => 'The connection date '.BusinessDate::LONG_AGO_MESSAGE]);
            }
            // Not added by hand in or before a closed month: it joined that month's missing-readings list afterwards.
            if (! $historical && ($closed = app(BillingPeriodService::class)->closedFrom(CarbonImmutable::parse($attributes['connectedAt']))) !== null) {
                throw ValidationException::withMessages(['connectedAt' => $closed->format('F Y').' is closed: date the connection after it, in an open month.']);
            }

            $connection = Connection::create([
                'customer_id' => $customer->id,
                'zone' => filled($attributes['zone']) ? trim($attributes['zone']) : null,
                'address' => filled($attributes['address']) ? trim($attributes['address']) : null,
                'connected_at' => $attributes['connectedAt'],
                'status' => 'ACTIVE',
            ]);
            $meter = Meter::takeForInstall((string) $attributes['meterNumber'], installedOn: CarbonImmutable::parse((string) $attributes['connectedAt']));
            MeterInstallation::create([
                'connection_id' => $connection->id,
                'meter_id' => $meter->id,
                'installed_at' => $attributes['connectedAt'],
                'initial_reading' => $attributes['initialReading'],
                'initial_reading_on' => $attributes['initialReadingOn'] ?? null,
                'created_by' => $actor->id,
            ]);

            return $connection;
        });
    }

    /** Change where a connection is: its zone and premises. */
    public function updateConnectionDetails(Connection $connection, ?string $zone, ?string $address, User $actor, ?string $tariffCategory = null): Connection
    {
        return $this->withLockedConnection($connection, function (Connection $connection) use ($zone, $address, $actor, $tariffCategory) {
            Staff::admin($actor);
            if ($tariffCategory !== null && ! array_key_exists($tariffCategory, TariffSchedule::CATEGORIES)) {
                throw ValidationException::withMessages(['editCategory' => 'Choose a tariff.']);
            }
            // Without a tariff for the month being read, every reading for this connection would be refused when
            // it is billed (the agent's readings were thrown away). Add the tariff first, then move the connection.
            if ($tariffCategory !== null && $tariffCategory !== $connection->tariff_category) {
                try {
                    app(BillingService::class)->findTariff(ReadingRound::openMonth(), $tariffCategory);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['editCategory' => 'There is no '.strtolower(TariffSchedule::CATEGORIES[$tariffCategory]).' tariff for '
                        .ReadingRound::openMonth()->format('F Y').' yet. Add one under Tariffs first, then change the category.']);
                }
            }
            $connection->update(['zone' => $zone, 'address' => filled($address) ? trim((string) $address) : null]
                + ($tariffCategory !== null ? ['tariff_category' => $tariffCategory] : []));

            return $connection;
        });
    }

    private function validateNotFuture(CarbonImmutable $date, string $field): void
    {
        if (BusinessDate::isFuture($date)) {
            throw ValidationException::withMessages([
                $field => 'Future service dates are not supported. Choose today or an earlier date.',
            ]);
        }
    }
}

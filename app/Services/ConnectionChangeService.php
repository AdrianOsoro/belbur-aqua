<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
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

/**
 * The start and end of a connection's life, beyond connect / disconnect / reconnect:
 *
 * - apply: a PENDING connection with no meter, for a new applicant (fee assessed, installation to do);
 * - install: put a meter on a pending connection and make it ACTIVE;
 * - close: final reading and bill, meter taken off, connection CLOSED for good;
 * - change owner: close for the outgoing customer (final bill stays theirs) and open a new connection
 *   for the incoming one with the same meter, its first bill measured from the final reading.
 *
 * Bills belong to a customer through their connection, so a connection never changes customer:
 * that would move the old owner's bills to the new owner.
 */
class ConnectionChangeService
{
    public function __construct(
        private ReadingService $readings,
        private ServiceFeeService $fees,
        private WorkOrderService $jobs,
    ) {}

    /** $allowSecond: the administrator confirmed a second application at the same premises is intended. */
    public function apply(Customer $customer, ?string $zone, ?string $address, User $actor, ?string $notes = null, string $tariffCategory = 'DOMESTIC', bool $allowSecond = false): Connection
    {
        if (! array_key_exists($tariffCategory, TariffSchedule::CATEGORIES)) {
            throw ValidationException::withMessages(['tariffCategory' => 'Choose a tariff.']);
        }

        return DB::transaction(function () use ($customer, $zone, $address, $actor, $notes, $tariffCategory, $allowSecond) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            if ($customer->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['zone' => 'Applications are for active customers.']);
            }
            // Two admins recording the same application (or one recording it twice) made two connections and two
            // installation jobs. A second one at the same premises needs saying so.
            $same = fn (?string $text) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
            $premises = $same($address);
            $pending = Connection::query()->where('customer_id', $customer->id)->where('status', 'PENDING')->get()
                ->first(fn (Connection $open) => $same($open->address) === $premises);
            if ($pending !== null && ! $allowSecond) {
                throw ValidationException::withMessages(['allowSecond' => 'This customer already has an application '.($premises === '' ? 'with no address' : 'at '.trim((string) $address))
                    .' waiting to be installed ('.$pending->connection_number.', perhaps just recorded by another administrator). Tick the box to record a second one anyway.']);
            }
            $connection = Connection::query()->create([
                'customer_id' => $customer->id, 'zone' => $zone, 'address' => filled($address) ? trim((string) $address) : null,
                'status' => 'PENDING', 'connected_at' => null, 'tariff_category' => $tariffCategory,
            ]);
            $this->jobs->raise('installation:'.$connection->id, [
                'type' => 'INSTALLATION', 'connection_id' => $connection->id,
                'title' => 'Install new connection '.$connection->connection_number,
                'description' => trim('New connection applied for. Assess and collect the new service fee, then install the meter and record it under Install meter.'.($notes ? "\n".$notes : '')),
            ], $actor);
            ActivityLog::record('applied', $connection, [], 'New connection applied for: '.$connection->connection_number);

            return $connection;
        });
    }

    /**
     * Install a meter on a pending connection. Refused while the connection's new service fee is unpaid,
     * unless the administrator gives a reason.
     */
    public function install(Connection $connection, string $meterNumber, string $initialReading, CarbonInterface $date, User $actor, ?string $unpaidFeeReason = null): MeterInstallation
    {
        $meterNumber = trim($meterNumber);
        $initialReading = $this->reading($initialReading, 'initialReading');
        $this->notFuture($date, 'installedAt');

        return DB::transaction(function () use ($connection, $meterNumber, $initialReading, $date, $actor, $unpaidFeeReason) {
            [$customer, $connection] = $this->lock($connection);
            $actor = Staff::admin($actor);
            if ($connection->status !== 'PENDING') {
                // Installed by another administrator meanwhile: say which meter, not only that it cannot be done.
                $current = $connection->meterInstallations()->whereNull('removed_at')->with('meter:id,meter_number')->first();
                throw ValidationException::withMessages(['meterNumber' => $current !== null
                    ? $connection->connection_number.' already has meter '.$current->meter->meter_number.' installed (perhaps just now by another administrator). Nothing was changed.'
                    : 'Only a pending connection can be installed.']);
            }
            // Not dated in or before a closed month (the connection joined that month's missing-readings list).
            if (($closed = app(BillingPeriodService::class)->closedFrom($date)) !== null) {
                throw ValidationException::withMessages(['installedAt' => $closed->format('F Y').' is closed: date the installation after it, in an open month.']);
            }
            // Water is turned on only for an active customer (one deactivated after applying got service).
            if ($customer->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['meterNumber' => 'This customer is no longer active. Reactivate them before installing the meter.']);
            }
            if ($meterNumber === '' || mb_strlen($meterNumber) > 50) {
                throw ValidationException::withMessages(['meterNumber' => 'Enter the meter number.']);
            }
            $fee = $connection->serviceFee()->first();
            if ($fee !== null && Decimal::compare($this->fees->balance($fee), '0') > 0 && trim((string) $unpaidFeeReason) === '') {
                throw ValidationException::withMessages(['unpaidFeeReason' => 'The new service fee still has KES '.Decimal::format($this->fees->balance($fee)).' unpaid. Collect it first, or give a reason to install anyway.']);
            }
            $meter = Meter::takeForInstall($meterNumber, installedOn: $date);
            $installation = MeterInstallation::query()->create([
                'connection_id' => $connection->id, 'meter_id' => $meter->id, 'installed_at' => $date->toDateString(),
                'initial_reading' => $initialReading, 'created_by' => $actor->id,
            ]);
            $connection->update(['status' => 'ACTIVE', 'connected_at' => $date->toDateString()]);
            $this->jobs->closeFor($connection->id, 'INSTALLATION', 'Meter '.$meter->meter_number.' installed on '.$date->format('j M Y').'.', $actor);
            ActivityLog::record('installed', $connection, [], 'Meter '.$meter->meter_number.' installed; connection active'.(filled($unpaidFeeReason) ? ' (fee unpaid: '.trim((string) $unpaidFeeReason).')' : ''));

            return $installation;
        });
    }

    /**
     * Close a connection for good. An active connection gets a final reading and bill for the month of
     * closing (unless the month is already billed, when the final reading must match that reading). The
     * meter comes off and goes back into stock. The customer's balance is untouched.
     */
    public function close(Connection $connection, ?string $finalReading, CarbonInterface $date, string $reason, User $actor): ConnectionStatusEvent
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say why the connection is closing.']);
        }
        $this->notFuture($date, 'closedAt');

        return DB::transaction(function () use ($connection, $finalReading, $date, $reason, $actor) {
            $event = $this->finish($connection, $finalReading, $date, $reason, $actor);
            $this->jobs->closeFor($connection->id, 'DISCONNECTION', 'Connection closed.', $actor, 'CANCELLED');
            app(UrgentJobs::class)->connectionOff($connection->id, $actor);
            // A cancelled application's installation visit is not left on the field list.
            $this->jobs->closeFor($connection->id, 'INSTALLATION', 'Application closed.', $actor, 'CANCELLED');
            // A closed connection is never reconnected: end its open request and field job too. The fee of a
            // reconnection that never happened is not charged (owner's decision, 13 Nov 2026).
            $this->jobs->closeFor($connection->id, 'RECONNECTION', 'Connection closed.', $actor, 'CANCELLED');
            // Nor a meter-fault job: the meter is off (it went back as faulty), and the job could never be done.
            $this->jobs->closeFor($connection->id, 'METER_FAULT', 'Connection closed; the meter came off and is marked faulty.', $actor, 'CANCELLED');
            ReconnectionRequest::query()->where('connection_id', $connection->id)->whereIn('status', ['PENDING', 'APPROVED'])
                ->get()->each(fn (ReconnectionRequest $request) => app(ReconnectionService::class)->cancelLocked($request, $connection->customer, $actor, 'the connection was closed ('.$reason.')'));

            return $event;
        });
    }

    /** @return Connection the new owner's connection */
    public function changeOwner(Connection $connection, Customer $newOwner, string $finalReading, CarbonInterface $date, User $actor): Connection
    {
        $this->notFuture($date, 'closedAt');

        return DB::transaction(function () use ($connection, $newOwner, $finalReading, $date, $actor) {
            $oldOwnerId = (int) Connection::query()->whereKey($connection->id)->value('customer_id');
            if ($oldOwnerId === $newOwner->id) {
                throw ValidationException::withMessages(['newOwner' => 'Choose the new owner: this customer already has the connection.']);
            }
            // Customer locks in id order, so a change in the other direction cannot deadlock.
            $owners = Customer::query()->whereIn('id', [$oldOwnerId, $newOwner->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $newOwner = $owners->get($newOwner->id) ?? throw ValidationException::withMessages(['newOwner' => 'That customer no longer exists.']);
            if ($newOwner->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['newOwner' => 'The new owner must be an active customer.']);
            }
            $stored = Connection::query()->findOrFail($connection->id);
            if ($stored->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['newOwner' => 'Only an active connection can change owner. Reconnect it first, or close it.']);
            }
            $installation = $stored->meterInstallations()->whereNull('removed_at')->first()
                ?? throw ValidationException::withMessages(['newOwner' => 'This connection has no meter to hand over.']);

            $oldOwner = $owners->get($oldOwnerId);
            $this->finish($stored, $finalReading, $date, 'Change of owner to '.$newOwner->customer_number, $actor, keepMeterInstalled: true);
            // The outgoing connection's field jobs and reconnection end with it, as on a close (a crew could cut
            // the new owner's water for the old owner's debt).
            // (Not a meter-fault job: the meter stays, so the job moves to the new owner's connection below.)
            foreach (['DISCONNECTION', 'RECONNECTION', 'INSTALLATION'] as $jobType) {
                $this->jobs->closeFor($stored->id, $jobType, 'Connection handed over to '.$newOwner->customer_number.'.', $actor, 'CANCELLED');
            }
            app(UrgentJobs::class)->connectionOff($stored->id, $actor);
            ReconnectionRequest::query()->where('connection_id', $stored->id)->whereIn('status', ['PENDING', 'APPROVED'])
                ->get()->each(fn (ReconnectionRequest $request) => app(ReconnectionService::class)->cancelLocked($request, $oldOwner ?? $stored->customer, $actor, 'the connection was handed over'));
            $final = (string) MeterInstallation::query()->whereKey($installation->id)->value('final_reading');

            // The new owner's first bill is next month's, measured from the final reading: the month of the
            // change is billed to the outgoing owner.
            // (The month after the one the final reading billed: a handover on the 1st billed the old owner a
            // December standing fee and started the new owner in January.)
            // (On any meter of the connection: a meter replaced late in a month has no reading of its own yet.)
            $finalBilled = Bill::query()->where('connection_id', $stored->id)->where('status', '!=', BillStatus::Void->value)->max('billing_period');
            // Never billed at all: from the handover month, but not before the old connection's own first month
            // (a handover before its billing started passes that month on, it was billed to nobody).
            $next = $finalBilled !== null
                ? CarbonImmutable::parse((string) $finalBilled)->startOfMonth()->addMonth()
                : CarbonImmutable::parse(max(CarbonImmutable::parse($date->toDateString())->startOfMonth()->toDateString(),
                    $stored->connected_at !== null ? CarbonImmutable::parse((string) $stored->connected_at)->startOfMonth()->toDateString() : '0000-00-00'));
            // Nothing billed for the handover month or before it (a handover on the 1st, or before the old
            // connection's billing started): the new owner starts in the handover month (it was billed to nobody).
            if ($next->toDateString() < CarbonImmutable::parse($date->toDateString())->startOfMonth()->toDateString()) {
                $next = CarbonImmutable::parse($date->toDateString())->startOfMonth();
            }
            $new = Connection::query()->create([
                'customer_id' => $newOwner->id, 'zone' => $stored->zone, 'address' => $stored->address, 'tariff_category' => $stored->tariff_category,
                'status' => 'ACTIVE', 'connected_at' => $next->toDateString(),
            ]);
            MeterInstallation::query()->create([
                'connection_id' => $new->id, 'meter_id' => $installation->meter_id, 'installed_at' => $date->toDateString(),
                'initial_reading' => $final, 'created_by' => $actor->id,
            ]);
            // The faulty meter stays on: its open fault job goes with it, or the new owner was billed from a
            // meter reported broken and no crew was sent to replace it.
            // (One job moves; a second one, made by hand beside a report, is the same work and is closed: both
            // taking the same key failed the handover with a database error.)
            WorkOrder::query()->open()->where('connection_id', $stored->id)->where('type', 'METER_FAULT')->orderByRaw('source IS NULL')->orderBy('id')->get()
                ->each(function (WorkOrder $order, int $i) use ($new, $newOwner, $stored, $actor) {
                    if ($i > 0) {
                        $order->update(['status' => 'CANCELLED', 'outcome' => 'Same meter fault as another job, moved to '.$new->connection_number.'.', 'completed_at' => now(), 'completed_by' => $actor->id]);
                        ActivityLog::record('cancelled', $order, [], $order->number().' cancelled: duplicate meter-fault job on a change of owner');

                        return;
                    }
                    $order->update(['connection_id' => $new->id, 'customer_id' => $newOwner->id, 'source' => 'meter-fault:'.$new->id,
                        'description' => trim(($order->description ?? '')."\n".'Moved from '.$stored->connection_number.' to '.$new->connection_number.' with the meter (change of owner).')]);
                    ActivityLog::record('moved', $order, [], $order->number().' moved to '.$new->connection_number.' with the meter (change of owner).');
                });
            ActivityLog::record('owner changed', $new, [], 'Took over '.$stored->connection_number.' from '.$oldOwner?->customer_number.' as '.$new->connection_number);

            return $new;
        });
    }

    /** Final reading/bill, meter off, CLOSED status and event. Locks customer then connection. */
    private function finish(Connection $connection, ?string $finalReading, CarbonInterface $date, string $reason, User $actor, bool $keepMeterInstalled = false): ConnectionStatusEvent
    {
        [$customer, $connection] = $this->lock($connection);
        $actor = Staff::admin($actor);
        if (! in_array($connection->status, ['ACTIVE', 'DISCONNECTED', 'PENDING'], true)) {
            throw ValidationException::withMessages(['reason' => 'This connection is already closed.']);
        }
        // Not dated in or before a closed month (a month already with the accountant lost or gained the
        // connection on its missing list; dated on the 1st with nothing to bill, its own month's refusal never ran).
        if (($closed = app(BillingPeriodService::class)->closedFrom($date)) !== null) {
            throw ValidationException::withMessages(['closedAt' => $closed->format('F Y').' is closed: date this after it, in an open month.']);
        }
        $latestEvent = $connection->statusEvents()->max('effective_date');
        if ($latestEvent !== null && $date->toDateString() < CarbonImmutable::parse($latestEvent)->toDateString()) {
            throw ValidationException::withMessages(['closedAt' => 'The closing date cannot be before the last disconnection or reconnection.']);
        }

        $installation = $connection->meterInstallations()->whereNull('removed_at')->lockForUpdate()->first();
        if ($installation !== null) {
            // Not before the meter was fitted or last read: the meter's history would end before it happened.
            $lastRead = $installation->readings()->max('reading_date');
            $earliest = max($installation->installed_at->toDateString(), $lastRead !== null ? CarbonImmutable::parse((string) $lastRead)->toDateString() : '0000-00-00');
            if ($date->toDateString() < $earliest) {
                throw ValidationException::withMessages(['closedAt' => 'Choose '.CarbonImmutable::parse($earliest)->format('j M Y').' or later: the meter was fitted or read on that day.']);
            }
            $final = $this->finalReading($installation, $connection, $finalReading, $date, $actor);
            $installation->update(['removed_at' => $date->toDateString(), 'final_reading' => $final, 'removal_reason' => $reason]);
            if (! $keepMeterInstalled) {
                // A meter reported faulty and never replaced comes back as faulty, not into stock: it could have
                // been fitted at another premises.
                // (Also a fault job cancelled only because the customer was deactivated: the meter was never fixed.)
                $faulty = WorkOrder::query()->where('connection_id', $connection->id)->where('type', 'METER_FAULT')
                    ->where(fn ($q) => $q->open()->orWhere(fn ($q) => $q->where('status', 'CANCELLED')->where('outcome', WorkOrderService::CUSTOMER_DEACTIVATED)
                        ->where('completed_at', '>=', $installation->created_at)))->exists(); // (cancelled while this meter was on)
                Meter::query()->whereKey($installation->meter_id)->update(['status' => $faulty ? 'FAULTY' : 'AVAILABLE', 'updated_at' => now()]);
            }
        }
        $previousStatus = $connection->status;
        $connection->update(['status' => 'CLOSED']);
        $event = ConnectionStatusEvent::query()->create([
            'connection_id' => $connection->id, 'event_type' => 'CLOSURE', 'effective_date' => $date->toDateString(),
            'reason' => mb_substr($reason, 0, 255), 'created_by' => $actor->id,
        ]);
        ActivityLog::record('closed', $connection, ['status' => [$previousStatus, 'CLOSED']], 'Connection closed: '.$reason);

        return $event;
    }

    /** The final reading, billing it when the connection is active and the month is not yet billed. */
    private function finalReading(MeterInstallation $installation, Connection $connection, ?string $value, CarbonInterface $date, User $actor): string
    {
        $last = MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
            ->orderByDesc('billing_period')->orderByDesc('id')->first();
        $baseline = (string) ($last->reading_value ?? $installation->initial_reading);
        if ($connection->status !== 'ACTIVE' || $value === null || trim($value) === '') {
            // Water was off (or no reading given): nothing more to bill.
            if ($connection->status === 'ACTIVE') {
                throw ValidationException::withMessages(['finalReading' => 'Enter the final meter reading.']);
            }

            // No reading given: the last reading stands (an unbilled month with water still gets its standing fee).
            $value = ($value === null || trim($value) === '') ? $baseline : $this->reading($value, 'finalReading');
            // A meter only counts up: a final reading below the last billed one is a misread.
            if (Decimal::compare($value, $baseline, 4) < 0) {
                // Below an estimate, not a real reading: the estimate is lowered to it first.
                $baseline = $this->trueUpTo($installation, CarbonImmutable::parse($date->toDateString())->startOfMonth()->addMonth(), $value, $actor);
            }
            // Water used before the disconnection and not billed yet: billed now, for the month of the
            // disconnection (it was stored as the final reading and never charged). A month with water and no bill
            // is billed even when the meter shows no more use: its standing fee is owed, as on an active close.
            $off = $connection->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('effective_date')->orderByDesc('id')->value('effective_date');
            $month = CarbonImmutable::parse((string) ($off ?? $date->toDateString()))->startOfMonth();
            $billing = app(BillingService::class);
            // Disconnected on the 1st: the last month with water is the one before.
            if ($billing->disconnectedAllMonth($connection, $month)) {
                $month = $month->subMonth();
            }
            $first = $billing->firstBillableMonth($connection);
            // (A month after one already billed is billable whatever the first bill month says.)
            $billable = ($first !== null && $month->toDateString() >= $first->toDateString())
                || MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')->whereDate('billing_period', '<', $month->toDateString())->exists();
            $readingFor = MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
                ->whereDate('billing_period', '>=', $month->toDateString())->orderByDesc('billing_period')->orderByDesc('id')->first();
            // Billed on a meter replaced that month (the old meter's last bill): the month is not unbilled, and this
            // meter's water in it cannot go on a second bill for the same month.
            $billedOnOtherMeter = $readingFor === null && $this->billedOnAnotherMeter($connection, $installation, $month);
            if ($billedOnOtherMeter) {
                if (Decimal::compare($value, $baseline, 4) > 0) {
                    throw ValidationException::withMessages(['finalReading' => $month->format('F Y').' was already billed on the meter replaced that month, so the new meter\'s water up to the disconnection cannot be billed as well. '
                        .'Close with the new meter\'s last reading ('.Decimal::format($baseline, 4).') and add any charge on the customer\'s account.']);
                }

                return $value;
            }
            // (Only when the disconnection date is known: without one there is no month to put it in.)
            $unbilled = $off !== null && $billable && $readingFor === null;
            // The month to bill is closed: reopening it is the way (an adjustment or a billing-run bill cannot be).
            if ($unbilled && app(BillingPeriodService::class)->isClosed($month)) {
                throw ValidationException::withMessages(['finalReading' => $month->format('F Y').' had water before the disconnection but no bill, and it is closed. '
                    .'Reopen '.$month->format('F Y').' on Billing, record this (the close or change of owner), then close the month again.']);
            }
            if (Decimal::compare($value, $baseline, 4) > 0 || $unbilled) {
                if (! $billable) {
                    // Disconnected on the day its billing started (a handover's new owner): no month of this
                    // connection had water, so there is nothing to bill it to.
                    if (Decimal::compare($value, $baseline, 4) > 0) {
                        throw ValidationException::withMessages(['finalReading' => 'This connection was disconnected the day its billing started, so no month of it can be billed for that water. '
                            .'Close it with the last reading ('.Decimal::format($baseline, 4).') and add any charge on the customer\'s account.']);
                    }

                    return $value;
                }
                if ($readingFor !== null && ! $readingFor->is_estimated) {
                    throw ValidationException::withMessages(['finalReading' => $readingFor->billing_period->format('F Y').' is already billed at '.Decimal::format((string) $readingFor->reading_value, 4)
                        .'. Close with that reading, or correct that bill first.']);
                }
                if ($readingFor !== null && app(BillingPeriodService::class)->isClosed($readingFor->billing_period)) {
                    throw ValidationException::withMessages(['finalReading' => $readingFor->billing_period->format('F Y').' is closed, so its estimated bill cannot be replaced with this reading. '
                        .'Reopen '.$readingFor->billing_period->format('F Y').' on Billing, record this (the close or change of owner), then close the month again.']);
                }
                try {
                    $this->readings->record($installation, $month, $date, $value, $actor, notes: 'Final reading on closing the connection (water used before the disconnection).',
                        expectedConnectionId: $connection->id, confirmedSameDayReadingId: $this->sameDayReading($installation, $date));
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['finalReading' => 'The water used before the disconnection could not be billed: '.collect($exception->errors())->flatten()->first()
                        .' Record the final bill on the billing run first, then close the connection.']);
                }
            }

            return $value;
        }
        $value = $this->reading($value, 'finalReading');
        // On the 1st, a little water since the previous month's real reading (in an open month, nothing read
        // after it): that reading is raised to the final one, not a new month billed with a standing fee for a
        // month with no supply.
        $previousMonth = CarbonImmutable::parse($date->toDateString())->startOfMonth()->subMonth();
        if ((int) CarbonImmutable::parse($date->toDateString())->day === 1 && $last !== null && ! $last->is_estimated
            && $last->billing_period->toDateString() === $previousMonth->toDateString() && Decimal::compare($value, (string) $last->reading_value, 4) > 0
            && ! app(BillingPeriodService::class)->isClosed($previousMonth)) {
            try {
                app(MeterReadingCorrectionService::class)->correct($last, $value, $actor, 'Final reading on closing the connection, taken on the 1st: the water belongs to '.$previousMonth->format('F Y').'.');
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['finalReading' => (string) collect($exception->errors())->flatten()->first()]);
            }

            return $value;
        }
        $month = $this->finalMonth($installation, $connection, $date, $value, $baseline);
        if ($month === null) {
            return $value;
        }
        if ($last !== null && ! $last->is_estimated && $last->billing_period->toDateString() === $month->toDateString()) {
            if (Decimal::compare($value, (string) $last->reading_value, 4) !== 0) {
                throw ValidationException::withMessages(['finalReading' => $month->format('F').' is already billed at '.Decimal::format((string) $last->reading_value, 4).'. Use that as the final reading, or correct that reading first.']);
            }

            return $value;
        }
        // This month already billed on the meter replaced in it: a second bill for the month is refused, so the
        // close waits for the next month (the message used to point to Monitoring and Corrections).
        if (($last === null || $last->billing_period->toDateString() !== $month->toDateString()) && $this->billedOnAnotherMeter($connection, $installation, $month)) {
            // No water on the new meter since: nothing to bill, the connection just closes.
            if (Decimal::compare($value, $baseline, 4) === 0) {
                return $value;
            }
            throw ValidationException::withMessages(['finalReading' => $month->format('F Y').' is already billed on the meter replaced this month. Close the connection from 1 '
                .$month->addMonth()->format('F Y').', or date it then: the new meter\'s water is billed with the final reading.']);
        }
        if (app(BillingPeriodService::class)->isClosed($month)) {
            throw ValidationException::withMessages(['finalReading' => $month->format('F Y').' is closed. Reopen it on Billing, record this (the close or change of owner), then close the month again (or date it in an open month).']);
        }
        if (Decimal::compare($value, $baseline, 4) < 0) {
            // Below an estimate, not below a real reading: the estimate is lowered to the real reading first, as an
            // ordinary reading does (the close used to be refused and the estimate charged instead).
            $baseline = $this->trueUpTo($installation, $month, $value, $actor);
            // On the 1st, with the estimate now lowered to this reading, no water is left for the new month.
            if ((int) CarbonImmutable::parse($date->toDateString())->day === 1 && Decimal::compare($value, $baseline, 4) === 0) {
                return $value;
            }
        }
        // The final bill, through the normal reading path (tariff, credit, audit).
        // A reading already taken that day (the agent read the meter on the move-out day) is not a reason to wait
        // until tomorrow: closing is the deliberate second reading.
        $this->readings->record($installation, $month, $date, $value, $actor, notes: 'Final reading on closing the connection.', expectedConnectionId: $connection->id,
            confirmedSameDayReadingId: $this->sameDayReading($installation, $date));

        return $value;
    }

    /**
     * The month a final reading bills, or null when there is nothing to bill (the meter shows no use since a
     * month already billed, and the new month has had no supply). Closed on the 1st, the new month had no supply.
     * Early in a month whose previous month has no reading yet, the previous month, as an agent's reading that
     * day would. Never a month before the connection's billing starts, one disconnected all month, or one
     * already billed on another (replaced) meter.
     */
    private function finalMonth(MeterInstallation $installation, Connection $connection, CarbonInterface $date, string $value, string $baseline): ?CarbonImmutable
    {
        $current = CarbonImmutable::parse($date->toDateString())->startOfMonth();
        $previous = $current->subMonth();
        $unchanged = Decimal::compare($value, $baseline, 4) === 0;
        $billingStarts = $connection->connected_at !== null ? CarbonImmutable::parse((string) $connection->connected_at)->startOfMonth() : null;
        // Before this connection's first billing month (a new owner leaving, or a handover to the wrong customer,
        // the same month): nothing of it can be billed yet.
        if ($billingStarts !== null && $current->lessThan($billingStarts)) {
            if ($unchanged) {
                return null;
            }
            throw ValidationException::withMessages(['finalReading' => 'Billing for this connection starts in '.$billingStarts->format('F Y').', so this water cannot be billed to it yet. '
                .'Close it with the starting reading ('.Decimal::format($baseline, 4).') and add any charge on the account, or close it from 1 '.$billingStarts->format('F Y').'.']);
        }
        $starts = max($installation->installed_at->copy()->startOfMonth()->toDateString(), $billingStarts?->toDateString() ?? '0000-00-00');
        // The month before, or (disconnected all of it) the last month with supply before that.
        while ($previous->toDateString() >= $starts && app(BillingService::class)->disconnectedAllMonth($connection, $previous)) {
            $previous = $previous->subMonth();
        }
        $previousAllowed = $previous->toDateString() >= $starts;
        // Read already, on this meter or on one replaced since.
        $previousBilled = MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
            ->whereDate('billing_period', '>=', $previous->toDateString())->exists()
            || Bill::query()->where('connection_id', $connection->id)->where('status', '!=', BillStatus::Void->value)->whereDate('billing_period', '>=', $previous->toDateString())->exists();
        // Billed only on an estimate in an open month: the final reading replaces it, as an agent's would.
        $previousEstimated = $previousBilled && ! Bill::query()->where('connection_id', $connection->id)->where('status', '!=', BillStatus::Void->value)->whereDate('billing_period', '>=', $previous->toDateString())
            ->whereHas('meterReading', fn ($q) => $q->where('is_estimated', false))->exists()
            && ! app(BillingPeriodService::class)->isClosed($previous);
        if ((int) CarbonImmutable::parse($date->toDateString())->day === 1) {
            if ($previousAllowed && (! $previousBilled || $previousEstimated) && ! app(BillingPeriodService::class)->isClosed($previous)) {
                return $previous;
            }
            // The month before was never billed and is closed: its standing fee went to nobody, or its water went on
            // the new month's bill. Reopening it is the way, as for the other closes.
            if ($previousAllowed && ! $previousBilled && app(BillingPeriodService::class)->isClosed($previous)) {
                throw ValidationException::withMessages(['finalReading' => $previous->format('F Y').' was never billed for this connection and is closed. '
                    .'Reopen '.$previous->format('F Y').' on Billing, do this, then close the month again (or date it later in the month).']);
            }

            // No supply in the new month yet: no water since, nothing to bill (a full standing fee was charged).
            return $unchanged ? null : $current;
        }

        // (An estimated previous month is replaced too, as an agent's reading that day would.)
        return $previousAllowed && (! $previousBilled || $previousEstimated) && ReadingRound::monthFor($date)->toDateString() === $previous->toDateString() ? $previous : $current;
    }

    /**
     * Lower the estimates before $month to the real final reading (refused when a real reading is above it),
     * and return the new last reading.
     */
    private function trueUpTo(MeterInstallation $installation, CarbonInterface $month, string $value, User $actor): string
    {
        $lastActual = (string) (MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
            ->where('is_estimated', false)->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value') ?? $installation->initial_reading);
        if (Decimal::compare($value, $lastActual, 4) < 0) {
            throw ValidationException::withMessages(['finalReading' => 'The final reading cannot be lower than the last actual reading ('.Decimal::format($lastActual, 4).').']);
        }
        try {
            $this->readings->trueUpEstimates($installation, $month, $value, $actor);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['finalReading' => (string) collect($exception->errors())->flatten()->first()]);
        }

        return (string) (MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
            ->orderByDesc('billing_period')->orderByDesc('id')->value('reading_value') ?? $installation->initial_reading);
    }

    /** Whether the connection has a bill for this month on a meter other than this one (replaced that month). */
    private function billedOnAnotherMeter(Connection $connection, MeterInstallation $installation, CarbonInterface $month): bool
    {
        return Bill::query()->where('connection_id', $connection->id)->where('status', '!=', BillStatus::Void->value)
            ->whereDate('billing_period', $month->toDateString())
            ->whereHas('meterReading', fn ($q) => $q->where('meter_installation_id', '!=', $installation->id))->exists();
    }

    private function sameDayReading(MeterInstallation $installation, CarbonInterface $date): ?int
    {
        $id = $installation->readings()->whereDate('reading_date', $date->toDateString())->max('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array{0: Customer, 1: Connection} */
    private function lock(Connection $connection): array
    {
        $customerId = (int) Connection::query()->whereKey($connection->id)->value('customer_id');
        $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
        $connection = Connection::query()->lockForUpdate()->findOrFail($connection->id);
        if ($connection->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['connection' => 'Connection ownership changed. Reload and try again.']);
        }

        return [$customer, $connection];
    }

    private function reading(string $value, string $field): string
    {
        try {
            return Decimal::nonNegative(trim($value), 4);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter a meter reading of zero or more.']);
        }
    }

    private function notFuture(CarbonInterface $date, string $field): void
    {
        if (BusinessDate::isFuture($date)) {
            throw ValidationException::withMessages([$field => 'The date cannot be in the future.']);
        }
        // (Nor a year typed wrong: 2016 for 2026 was saved as the connection's history.)
        if (BusinessDate::isLongAgo($date)) {
            throw ValidationException::withMessages([$field => 'The date '.BusinessDate::LONG_AGO_MESSAGE]);
        }
    }
}

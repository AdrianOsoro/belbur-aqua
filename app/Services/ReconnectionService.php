<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentAllocationAdjustment;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReconnectionService
{
    public function __construct(
        private CustomerConnectionLifecycleService $lifecycle,
        private AccountService $accounts,
        private PaymentService $payments,
    ) {}

    public function request(Connection $connection, User $actor, ?string $notes = null, ?int $expectedDisconnectionId = null, ?string $operationKey = null): ReconnectionRequest
    {
        return $this->lifecycle->withLockedConnection($connection, function (Connection $connection, Customer $customer) use ($actor, $notes, $expectedDisconnectionId, $operationKey) {
            $actor = Staff::admin($actor);
            $this->lifecycle->assertActiveCustomer($customer);
            $cycleId = $this->latestDisconnectionId($connection);
            // Omitted intent is supported only for legacy connections without event history.
            Idempotency::assertValidKey($operationKey);
            if (($operationKey === null && ($cycleId !== null || $expectedDisconnectionId !== null))
                || $cycleId !== $expectedDisconnectionId) {
                throw ValidationException::withMessages(['request' => 'Reconnection intent is stale or invalid. Select the connection again.']);
            }
            $hash = Idempotency::hash([
                $connection->id, $customer->id, $expectedDisconnectionId, $actor->id, $notes,
            ]);
            if ($replay = Idempotency::replay(ReconnectionRequest::query()->lockForUpdate(), $operationKey, $hash, 'request_payload_hash')) {
                $this->ownership($replay, $customer);
                $this->currentCycle($replay, $connection);
                if ($replay->status === 'CONFIRMED') {
                    $this->currentConfirmation($replay, $connection);
                } else {
                    $this->disconnected($connection);
                }

                return $replay;
            }
            $this->disconnected($connection);
            $existing = ReconnectionRequest::query()->where('connection_id', $connection->id)
                ->whereIn('status', ['PENDING', 'APPROVED'])->lockForUpdate()->first(); // a cancelled request does not block a new one
            if ($existing) {
                $this->ownership($existing, $customer);
                $this->currentCycle($existing, $connection);

                // One charge per current cycle. A fresh selection can resume it,
                // but never replace its original assessment payload or audit actor.
                return $existing;
            }
            $fee = Decimal::normalize((string) config('billing.reconnection_fee', '1000.00'), 2);
            if (Decimal::compare($fee, '0') < 0 || Decimal::compare($fee, '9999999999.99') > 0) {
                throw ValidationException::withMessages(['fee' => 'Configured reconnection fee is outside the supported range.']);
            }
            $request = ReconnectionRequest::create([
                'request_number' => 'REC-'.Str::uuid(), 'customer_id' => $customer->id,
                'connection_id' => $connection->id, 'fee_amount' => $fee, 'assessed_at' => BusinessDate::today(),
                'requested_by' => $actor->id, 'notes' => $notes, 'status' => 'PENDING',
                'disconnection_event_id' => $expectedDisconnectionId,
                'operation_key' => $operationKey ?? (string) Str::uuid(),
                'request_payload_hash' => $hash,
            ]);
            $this->payments->applyCustomerCredit($customer);

            return $request->refresh();
        });
    }

    public function approve(ReconnectionRequest $request, User $actor, bool $allowWaterArrears = false, bool $allowUnpaidFee = false, ?string $reason = null): ReconnectionRequest
    {
        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($actor, $allowWaterArrears, $allowUnpaidFee, $reason) {
            $actor = Staff::admin($actor);
            $this->disconnected($connection);
            $this->currentCycle($request, $connection);
            $this->lifecycle->assertActiveCustomer($customer);
            if ($request->status === 'CONFIRMED') {
                throw ValidationException::withMessages(['request' => 'This request is already confirmed.']);
            }
            // A cancelled request (another admin, or a stale screen) is not approved: water went back on with
            // no fee and no reason.
            if (! in_array($request->status, ['PENDING', 'APPROVED'], true) || $request->cancelled_at !== null) {
                throw ValidationException::withMessages(['request' => 'This request was cancelled. Start a new request to reconnect.']);
            }
            $reason = $reason === null ? null : trim($reason);
            if (($allowWaterArrears || $allowUnpaidFee) && ! filled($reason)) {
                throw ValidationException::withMessages(['reason' => 'A reason is required for each requested financial exception.']);
            }
            $water = $this->accounts->overdueWaterArrears($customer); // only overdue water blocks a reconnection
            $fee = $this->feeOutstanding($request);
            $this->eligible($water, $fee, $allowWaterArrears, $allowUnpaidFee);
            $request->approvals()->create([
                'approved_by' => $actor->id, 'water_arrears' => $water, 'fee_outstanding' => $fee,
                'allow_water_arrears' => $allowWaterArrears, 'allow_unpaid_fee' => $allowUnpaidFee,
                'reason' => $reason, 'approved_at' => now(),
            ]);
            $request->update(['status' => 'APPROVED']);
            app(WorkOrderService::class)->raise('reconnection:'.$request->id, [
                'type' => 'RECONNECTION', 'connection_id' => $connection->id, 'priority' => 'URGENT',
                'title' => 'Reconnect '.$connection->connection_number,
                'description' => 'Approved reconnection '.$request->request_number.'. Once the water is back on, press Record reconnection on this job.',
            ], $actor);

            return $request;
        });
    }

    public function confirm(ReconnectionRequest $request, CarbonInterface $effectiveDate, User $actor, ?string $notes = null): ConnectionStatusEvent
    {
        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($effectiveDate, $actor, $notes) {
            $actor = Staff::admin($actor);
            $this->lifecycle->assertActiveCustomer($customer);
            $this->currentCycle($request, $connection);
            if ($request->status === 'CANCELLED' || $request->cancelled_at !== null) {
                throw ValidationException::withMessages(['request' => 'This request was cancelled. Start a new request to reconnect.']);
            }
            if ($request->status === 'CONFIRMED') {
                $this->currentConfirmation($request, $connection);
                $event = ConnectionStatusEvent::query()->findOrFail($request->status_event_id);
                if ($event->effective_date->toDateString() !== $effectiveDate->toDateString()) {
                    throw ValidationException::withMessages(['effective_date' => 'This request was already confirmed on another date.']);
                }

                return $event;
            }
            $this->disconnected($connection);
            $this->lifecycle->assertActiveCustomer($customer);
            if ($request->status !== 'APPROVED') {
                throw ValidationException::withMessages(['request' => 'Approve the reconnection request before confirmation.']);
            }
            $approval = $request->approvals()->orderByDesc('id')->firstOrFail();
            $this->eligible($this->accounts->overdueWaterArrears($customer), $this->feeOutstanding($request), $approval->allow_water_arrears, $approval->allow_unpaid_fee);
            $this->lifecycle->validateEffectiveDate($connection, $effectiveDate);
            // Not in a month already closed: dated back into months closed as off all month, those months were billed
            // a standing fee each and came back on the missing-readings list. (Recording it after the crew restored the
            // water, in an open month, is fine.)
            // (Nor before one: dated into an open January, a closed February off all month was billed all the same.)
            if (($closed = app(BillingPeriodService::class)->closedFrom($effectiveDate)) !== null) {
                throw ValidationException::withMessages(['effective_date' => $closed->format('F Y').' is closed: date the reconnection after it, in an open month.']);
            }
            $connection->update(['status' => 'ACTIVE']);
            $event = ConnectionStatusEvent::create([
                'connection_id' => $connection->id, 'event_type' => 'RECONNECTION',
                'effective_date' => $effectiveDate, 'reason' => null, 'reconnection_fee' => $request->fee_amount,
                'notes' => $notes, 'created_by' => $actor->id,
            ]);
            $request->update([
                'status' => 'CONFIRMED', 'confirmed_at' => now(), 'confirmed_by' => $actor->id,
                'status_event_id' => $event->id,
            ]);
            app(WorkOrderService::class)->closeFor($connection->id, 'RECONNECTION', 'Reconnection confirmed for '.$effectiveDate->format('j M Y').'.', $actor);

            return $event;
        });
    }

    /**
     * After money leaves a customer's account (a payment reversed or moved), re-check their approved
     * reconnections. One that no longer qualifies goes back to pending and its field job is closed, so a
     * crew does not turn the water on for an approval that has lost its fee payment. Call with the
     * customer locked.
     *
     * @return int approvals withdrawn
     */
    public function withdrawIneligibleApprovals(Customer $customer, User $actor, string $why): int
    {
        $withdrawn = 0;
        $requests = ReconnectionRequest::query()->with('latestApproval')->where('customer_id', $customer->id)->where('status', 'APPROVED')->get();
        foreach ($requests as $request) {
            $approval = $request->latestApproval;
            try {
                $this->eligible($this->accounts->overdueWaterArrears($customer), $this->feeOutstanding($request),
                    (bool) $approval?->allow_water_arrears, (bool) $approval?->allow_unpaid_fee);

                continue;
            } catch (ValidationException) {
                // No longer eligible: withdraw below.
            }
            $request->update(['status' => 'PENDING']);
            app(WorkOrderService::class)->closeFor($request->connection_id, 'RECONNECTION', 'Approval withdrawn ('.$why.'): do not reconnect.', $actor, 'CANCELLED');
            ActivityLog::record('approval withdrawn', $request, ['status' => ['APPROVED', 'PENDING']], 'Reconnection approval withdrawn: '.$why.'. Approve it again once it qualifies.');
            $withdrawn++;
        }

        return $withdrawn;
    }

    /**
     * What is still to pay on the fee. Credit on the account counts too: credit adjustments (an opening credit,
     * a write-off) are never allocated to anything, so a customer who owed nothing at all was refused and told
     * to pay the fee again. The fee is capped at what the customer owes beyond bills not yet due.
     */
    public function feeOutstanding(ReconnectionRequest $request): string
    {
        if ($request->status === 'CANCELLED') {
            return '0.00';
        }
        $remaining = Decimal::subtract((string) $request->fee_amount, (string) $request->paymentAllocations()->sum('amount'));
        if (Decimal::compare($remaining, '0') <= 0) {
            return '0.00';
        }
        $customer = Customer::query()->findOrFail($request->customer_id);
        $accounts = app(AccountService::class);
        $owedNow = Decimal::subtract($accounts->accountBalance($customer), $accounts->notYetDue($customer));

        return Decimal::compare($owedNow, '0') <= 0 ? '0.00' : (Decimal::compare($owedNow, $remaining) < 0 ? $owedNow : $remaining);
    }

    /**
     * Cancel a request that will not go ahead (the customer changed their mind, the connection is closing).
     * The fee is not charged: anything paid towards it becomes credit and is applied to what they owe.
     */
    public function cancel(ReconnectionRequest $request, User $actor, string $reason): ReconnectionRequest
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say why the request is cancelled (at least 3 characters).']);
        }

        return $this->locked($request, function (ReconnectionRequest $request, Connection $connection, Customer $customer) use ($actor, $reason) {
            $actor = Staff::admin($actor);
            if (! in_array($request->status, ['PENDING', 'APPROVED'], true)) {
                throw ValidationException::withMessages(['request' => 'Only a pending or approved request can be cancelled.']);
            }
            $this->cancelLocked($request, $customer, $actor, $reason);

            return $request;
        });
    }

    /** Cancel with the customer locked (also used when a connection is closed). */
    public function cancelLocked(ReconnectionRequest $request, Customer $customer, User $actor, string $reason): void
    {
        $fee = (string) $request->fee_amount;
        foreach ($request->paymentAllocations()->where('amount', '>', 0)->lockForUpdate()->get() as $allocation) {
            PaymentAllocationAdjustment::create([
                'payment_allocation_id' => $allocation->id, 'previous_amount' => (string) $allocation->amount, 'new_amount' => '0.00',
                'reason' => 'Reconnection '.$request->request_number.' cancelled: '.$reason, 'adjusted_by' => $actor->id,
            ]);
            $allocation->update(['amount' => '0.00']);
        }
        $request->forceFill(['status' => 'CANCELLED', 'cancelled_at' => now(), 'fee_amount' => '0.00'])->save();
        app(WorkOrderService::class)->closeFor($request->connection_id, 'RECONNECTION', 'Reconnection cancelled: '.$reason, $actor, 'CANCELLED');
        ActivityLog::record('cancelled', $request, ['fee_amount' => [$fee, '0.00']],
            'Reconnection cancelled ('.$reason.'). The KES '.Decimal::format($fee).' fee is not charged.');
        app(PaymentService::class)->reallocateOldestFirst($customer, $actor, 'reconnection '.$request->request_number.' cancelled');
    }

    /** Re-check every approved reconnection (the daily review): bills fall due and charges are added after approval. */
    public function withdrawAllIneligible(User $actor): int
    {
        $withdrawn = 0;
        $ids = ReconnectionRequest::query()->where('status', 'APPROVED')->distinct()->pluck('customer_id')->map(fn ($id): int => (int) $id);
        foreach ($ids as $customerId) {
            $withdrawn += DB::transaction(function () use ($customerId, $actor): int {
                $customer = Customer::query()->lockForUpdate()->whereKey($customerId)->first();

                return $customer === null ? 0 : $this->withdrawIneligibleApprovals($customer, $actor, 'it no longer qualifies');
            });
        }

        return $withdrawn;
    }

    /** A disconnection for unpaid bills (the reason staff give; not a customer moving out or a vacant house). */
    public const ARREARS_REASON = '/non[-\s]?payment|arrears|unpaid|overdue|debt/i';

    /**
     * Run a customer's reconnections forward on their own (billing.reconnection_automatic): for a connection
     * disconnected for unpaid bills, a payment since the disconnection with no overdue water left opens the
     * request (the fee is charged and any credit applied to it); once the fee is paid too, it is approved and
     * the urgent field job raised. Staff only confirm the water is back on. Anything that does not qualify is
     * left for staff, as before. Returns what was done.
     *
     * @return array{requested: int, approved: int}
     */
    public function advanceAutomatically(Customer $customer): array
    {
        $done = ['requested' => 0, 'approved' => 0];
        if (! config('billing.reconnection_automatic', false)) {
            return $done;
        }
        $system = Staff::automatic();
        $connections = Connection::query()->where('customer_id', $customer->id)->where('status', 'DISCONNECTED')->orderBy('id')->get();
        foreach ($connections as $connection) {
            try {
                $request = ReconnectionRequest::query()->where('connection_id', $connection->id)->whereIn('status', ['PENDING', 'APPROVED'])->first();
                if ($request === null) {
                    $event = $connection->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('id')->first();
                    $paidSince = $event !== null && Payment::query()->where('customer_id', $customer->id)->whereNull('reversed_at')
                        ->where('created_at', '>', $event->created_at)->exists();
                    // A request staff cancelled for this disconnection (the customer does not want the water back) is
                    // their decision: the next payment does not open another one and charge the fee again.
                    $cancelled = $event !== null && ReconnectionRequest::query()->where('connection_id', $connection->id)
                        ->where('disconnection_event_id', $event->id)->where('status', 'CANCELLED')->exists();
                    if ($event === null || $cancelled || preg_match(self::ARREARS_REASON, (string) $event->reason) !== 1 || ! $paidSince
                        || Customer::query()->whereKey($customer->id)->value('status') !== 'ACTIVE'
                        || Decimal::compare($this->accounts->overdueWaterArrears($customer->fresh()), '0') > 0) {
                        continue;
                    }
                    $request = DB::transaction(function () use ($customer, $connection, $system, $event): ?ReconnectionRequest {
                        // Asked again under the customer's lock: a payment reversed meanwhile leaves the arrears, and no fee is charged.
                        $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);

                        return Decimal::compare($this->accounts->overdueWaterArrears($locked), '0') > 0 ? null
                            : $this->request($connection, $system, 'Requested automatically: the customer paid the overdue water bills.', $event->id, (string) Str::uuid());
                    });
                    if ($request === null) {
                        continue;
                    }
                    ActivityLog::record('requested automatically', $request, [], 'Reconnection requested automatically for '.$connection->connection_number.': overdue water paid. KES '.Decimal::format((string) $request->fee_amount).' fee charged.');
                    $done['requested']++;
                }
                if ($request->status === 'PENDING'
                    && Decimal::compare($this->accounts->overdueWaterArrears($customer->fresh()), '0') <= 0
                    && Decimal::compare($this->feeOutstanding($request->fresh()), '0') <= 0) {
                    $this->approve($request, $system);
                    ActivityLog::record('approved automatically', $request, [], 'Reconnection approved automatically for '.$connection->connection_number.': overdue water and the fee are paid. Urgent field job raised.');
                    $done['approved']++;
                }
            } catch (ValidationException) {
                // Changed meanwhile (another admin, a reversal): left for staff, as without automation.
            }
        }

        return $done;
    }

    /**
     * Customers whose reconnection may now move on: a pending request, or a connection disconnected for unpaid
     * bills with a payment since. For the scheduled sweep, which catches anything the after-payment run missed.
     *
     * @return list<int>
     */
    public function automaticCandidates(): array
    {
        $pending = ReconnectionRequest::query()->where('status', 'PENDING')->pluck('customer_id');
        $paidSince = DB::table('connections as c')->where('c.status', 'DISCONNECTED')
            // No request at all since the disconnection (an open one is in $pending; a cancelled one stands).
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reconnection_requests as r')->whereColumn('r.connection_id', 'c.id')
                ->whereRaw("r.disconnection_event_id = (SELECT MAX(e.id) FROM connection_status_events e WHERE e.connection_id = c.id AND e.event_type = 'DISCONNECTION')"))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('payments as p')->whereColumn('p.customer_id', 'c.customer_id')->whereNull('p.reversed_at')
                ->whereRaw("p.created_at > (SELECT MAX(e.created_at) FROM connection_status_events e WHERE e.connection_id = c.id AND e.event_type = 'DISCONNECTION')"))
            ->pluck('c.customer_id');

        return array_values($pending->merge($paidSince)->map(fn ($id): int => (int) $id)->unique()->sort()->all());
    }

    private function locked(ReconnectionRequest $request, callable $operation): mixed
    {
        $stored = ReconnectionRequest::query()->findOrFail($request->id);

        return $this->lifecycle->withLockedConnection(Connection::query()->findOrFail($stored->connection_id), function (Connection $connection, Customer $customer) use ($stored, $operation) {
            $fresh = ReconnectionRequest::query()->lockForUpdate()->findOrFail($stored->id);
            $this->ownership($fresh, $customer);
            if ($fresh->connection_id !== $connection->id) {
                throw ValidationException::withMessages(['request' => 'Request ownership changed. Reload and try again.']);
            }

            return $operation($fresh, $connection, $customer);
        });
    }

    private function ownership(ReconnectionRequest $request, Customer $customer): void
    {
        if ($request->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['request' => 'Request ownership changed. Reload and try again.']);
        }
    }

    private function disconnected(Connection $connection): void
    {
        if ($connection->status !== 'DISCONNECTED') {
            throw ValidationException::withMessages(['connection' => 'Only a disconnected connection can be reconnected.']);
        }
    }

    private function latestDisconnectionId(Connection $connection): ?int
    {
        return $connection->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('id');
    }

    private function currentCycle(ReconnectionRequest $request, Connection $connection): void
    {
        if ($request->disconnection_event_id !== $this->latestDisconnectionId($connection)) {
            throw ValidationException::withMessages(['request' => 'This request belongs to an older disconnection cycle. Select the connection again.']);
        }
    }

    private function currentConfirmation(ReconnectionRequest $request, Connection $connection): void
    {
        if ($connection->status !== 'ACTIVE'
            || $connection->statusEvents()->orderByDesc('id')->value('id') !== $request->status_event_id) {
            throw ValidationException::withMessages(['request' => 'This historical confirmation does not represent the current service state.']);
        }
    }

    private function eligible(string $water, string $fee, bool $allowWater, bool $allowFee): void
    {
        if (Decimal::compare($water, '0') > 0 && ! $allowWater) {
            throw ValidationException::withMessages(['water_arrears' => 'Pay the overdue water bills, or explicitly approve a water-arrears exception.']);
        }
        if (Decimal::compare($fee, '0') > 0 && ! $allowFee) {
            throw ValidationException::withMessages(['fee' => 'Pay the reconnection fee or explicitly approve an unpaid-fee exception.']);
        }
    }
}

<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Queries\CollectionsWorklist;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Staff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Raises, updates and closes jobs. Administrators manage jobs; the app also raises some itself (a
 * meter reported broken, a reconnection approved, a disconnection ordered) and closes them when the
 * matching record is made (meter replaced, reconnection confirmed, disconnection recorded).
 */
class WorkOrderService
{
    /** The outcome of jobs cancelled because their customer was deactivated (the work itself was never done). */
    public const CUSTOMER_DEACTIVATED = 'Customer deactivated.';

    /**
     * @param  array{type: string, title?: string|null, description?: string|null, priority?: string|null, customer_id?: int|null, connection_id?: int|null, zone?: string|null, assignee?: string|null, due_on?: string|null}  $data
     */
    public function create(array $data, User $actor): WorkOrder
    {
        return DB::transaction(function () use ($data, $actor) {
            $actor = Staff::admin($actor);

            return $this->insert($this->validated($data), $actor, null);
        });
    }

    /** A "do by" date: a real calendar day (30 February was saved as 2 March), with the app's year check. */
    private static function assertDueOn(?string $dueOn): void
    {
        if ($dueOn !== null && Validator::make(['due_on' => $dueOn], ['due_on' => ['date_format:Y-m-d', 'date']])->fails()) {
            throw ValidationException::withMessages(['due_on' => 'Enter a real "do by" date, with a four-figure year.']);
        }
    }

    /**
     * A meter fault job for a connection: raised, and for an inactive customer cancelled at once as for a deactivated
     * customer (no crew to a customer whose water is off; reactivating reopens it, and closing the connection still
     * returns the meter as faulty). Used by every way of reporting a fault.
     *
     * @param  array<string, mixed>  $data
     */
    public function raiseMeterFault(int $connectionId, array $data, User $actor): WorkOrder
    {
        $customerId = Connection::query()->whereKey($connectionId)->value('customer_id');
        // (Reported again while the customer is still inactive: the job already cancelled for this meter is the record;
        // each report made and cancelled another, and every toast named a new job.)
        if (Customer::query()->whereKey($customerId)->value('status') !== 'ACTIVE'
            && ! WorkOrder::query()->open()->where('source', 'meter-fault:'.$connectionId)->exists()) {
            $installedAt = MeterInstallation::query()->where('connection_id', $connectionId)->whereNull('removed_at')->value('created_at');
            $earlier = WorkOrder::query()->where('source', 'meter-fault:'.$connectionId)->where('status', 'CANCELLED')->where('outcome', self::CUSTOMER_DEACTIVATED)
                ->when($installedAt !== null, fn ($q) => $q->where('completed_at', '>=', $installedAt))->latest('id')->first();
            if ($earlier !== null) {
                return $earlier;
            }
        }
        $job = $this->raise('meter-fault:'.$connectionId, ['type' => 'METER_FAULT', 'connection_id' => $connectionId] + $data, $actor);
        if ($job->isOpen() && Customer::query()->whereKey($customerId)->value('status') !== 'ACTIVE') {
            $job->update(['status' => 'CANCELLED', 'outcome' => self::CUSTOMER_DEACTIVATED, 'completed_at' => now(), 'completed_by' => $actor->id]);
            ActivityLog::record('cancelled', $job, [], $job->number().' cancelled: '.self::CUSTOMER_DEACTIVATED);
        }

        return $job;
    }

    /**
     * Raise a job on the app's behalf, once while it is open: a second call with the same source returns
     * the open job. The actor is whoever's action caused it (it may be a meter agent's report).
     *
     * @param  array{type: string, title?: string|null, description?: string|null, priority?: string|null, customer_id?: int|null, connection_id?: int|null, zone?: string|null, due_on?: string|null}  $data
     */
    public function raise(string $source, array $data, User $actor): WorkOrder
    {
        // Any active staff member: a meter agent's field report raises a meter-fault job.
        $actor = Staff::readingRecorder($actor);
        $existing = WorkOrder::query()->open()->where('source', $source)->first()
            // A job added by hand for the same disconnection or reconnection is the same work: no second one.
            // (A meter fault too: a report beside a hand-made fault job made two, and a change of owner then failed.)
            ?? (in_array($data['type'], ['DISCONNECTION', 'RECONNECTION', 'METER_FAULT'], true) && ! empty($data['connection_id'])
                ? WorkOrder::query()->open()->where('type', $data['type'])->where('connection_id', $data['connection_id'])->first() : null);
        if ($existing) {
            // A hand-made job taken over for arrears (or a reconnection) now belongs to that work: it closes
            // with it when the customer pays. It used to stay open, and a crew could be sent to a paid-up customer.
            if ($existing->source === null && str_starts_with($source, str_replace('_', '-', strtolower((string) $data['type'])).':')) {
                $existing->update(['source' => $source, 'customer_id' => $existing->customer_id ?? ($data['customer_id'] ?? Connection::query()->whereKey($data['connection_id'] ?? 0)->value('customer_id'))]);
            }

            return $existing;
        }
        try {
            return DB::transaction(fn () => $this->insert($this->validated($data), $actor, $source));
        } catch (UniqueConstraintViolationException) {
            return WorkOrder::query()->open()->where('source', $source)->firstOrFail();
        }
    }

    /**
     * @param  array{status?: string, priority?: string, assignee?: string|null, due_on?: string|null, description?: string|null, title?: string}  $changes
     * @param  array<string, string>|null  $seen  the details as the screen showed them (refused if changed since)
     */
    public function update(WorkOrder $order, array $changes, User $actor, ?array $seen = null): WorkOrder
    {
        return DB::transaction(function () use ($order, $changes, $actor, $seen) {
            $actor = Staff::admin($actor);
            $order = WorkOrder::query()->lockForUpdate()->findOrFail($order->id);
            // (Saved from a panel opened before another administrator changed the job: their assignee was erased.)
            if ($seen !== null) {
                $now = ['assignee' => (string) $order->assignee, 'due_on' => (string) $order->due_on?->toDateString(), 'priority' => (string) $order->priority];
                foreach ($seen as $field => $value) {
                    if (array_key_exists($field, $now) && $now[$field] !== (string) $value) {
                        throw ValidationException::withMessages(['status' => 'Another administrator changed this job meanwhile. Reopen it to see their changes, then save again.']);
                    }
                }
            }
            if (! $order->isOpen()) {
                throw ValidationException::withMessages(['status' => 'This job is closed. Reopen it to change it.']);
            }
            if (isset($changes['status']) && ! in_array($changes['status'], WorkOrder::OPEN_STATUSES, true)) {
                throw ValidationException::withMessages(['status' => 'Use Complete or Cancel to close a job.']);
            }
            if (isset($changes['priority']) && ! array_key_exists($changes['priority'], WorkOrder::PRIORITIES)) {
                throw ValidationException::withMessages(['priority' => 'Choose a priority.']);
            }
            // (Checked as on a new job: "Do by" saved here was not, and a year typed "20266" was stored as 2006.)
            if (array_key_exists('due_on', $changes)) {
                self::assertDueOn(filled($changes['due_on']) ? (string) $changes['due_on'] : null);
            }
            $order->update(array_intersect_key($changes, array_flip(['status', 'priority', 'assignee', 'due_on', 'description', 'title'])));

            return $order;
        });
    }

    public function complete(WorkOrder $order, string $outcome, User $actor, ?string $photoPath = null): WorkOrder
    {
        $outcome = trim($outcome);
        if (mb_strlen($outcome) < 3) {
            throw ValidationException::withMessages(['outcome' => 'Say what was done.']);
        }
        // Completing the job does not change the connection: the water would be off while the app kept billing
        // it as active. These jobs close themselves when the change is recorded on its own page.
        $connection = $order->connection_id !== null ? Connection::query()->find($order->connection_id) : null;
        if ($order->type === 'DISCONNECTION' && $connection !== null && $connection->status === 'ACTIVE') {
            throw ValidationException::withMessages(['outcome' => 'Use Record disconnection on this job once the water is off: that closes it.']);
        }
        if ($order->type === 'RECONNECTION' && $connection !== null && $connection->status === 'DISCONNECTED') {
            throw ValidationException::withMessages(['outcome' => 'Use Record reconnection on this job once the water is back on: that closes it.']);
        }
        if ($order->type === 'INSTALLATION' && $connection !== null && $connection->status === 'CLOSED') {
            throw ValidationException::withMessages(['outcome' => 'This application was closed: there is nothing to install.']);
        }
        if ($order->type === 'INSTALLATION' && $connection !== null && $connection->status === 'PENDING') {
            throw ValidationException::withMessages(['outcome' => 'Record the meter installation on the customer\'s Connections tab: that closes this job.']);
        }

        return $this->close($order, 'DONE', $outcome, $actor, $photoPath);
    }

    public function cancel(WorkOrder $order, string $reason, User $actor): WorkOrder
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['outcome' => 'Say why the job is cancelled.']);
        }

        return $this->close($order, 'CANCELLED', $reason, $actor);
    }

    public function reopen(WorkOrder $order, User $actor): WorkOrder
    {
        return DB::transaction(function () use ($order, $actor) {
            $actor = Staff::admin($actor);
            $order = WorkOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->isOpen()) {
                return $order;
            }
            if ($order->connection_id !== null && Connection::query()->whereKey($order->connection_id)->value('status') === 'CLOSED') {
                throw ValidationException::withMessages(['status' => 'The connection is closed: this job cannot be reopened.']);
            }
            if ($order->customer_id !== null && Customer::query()->whereKey($order->customer_id)->value('status') !== 'ACTIVE') {
                throw ValidationException::withMessages(['status' => 'The customer is inactive: reactivate them before reopening this job.']);
            }
            // A collections field job only while the customer is still due: one cancelled because they paid or
            // agreed a plan was reopened, and a crew could be sent to a paid-up customer.
            if ($order->type === 'DISCONNECTION' && str_starts_with((string) $order->source, 'disconnection:') && $order->customer_id !== null) {
                Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
                if (Connection::query()->whereKey($order->connection_id)->value('status') !== 'ACTIVE' || ! app(CollectionsWorklist::class)->isDue((int) $order->customer_id)) {
                    throw ValidationException::withMessages(['status' => 'The customer is no longer due for disconnection (paid, on a payment plan or on hold, or the water is already off): this job cannot be reopened.']);
                }
            }
            // An installation job only while the connection still waits for its meter (a finished one was reopened
            // and a crew sent to install a meter already installed).
            if ($order->type === 'INSTALLATION' && $order->connection_id !== null && Connection::query()->whereKey($order->connection_id)->value('status') !== 'PENDING') {
                throw ValidationException::withMessages(['status' => 'The meter is already installed on this connection: this job cannot be reopened.']);
            }
            // A reconnection job only while its request is approved and the water still off: one cancelled with its
            // request (or done) was reopened, and a crew could turn on water nobody had approved.
            if ($order->type === 'RECONNECTION' && str_starts_with((string) $order->source, 'reconnection:')) {
                $request = ReconnectionRequest::query()->find((int) substr((string) $order->source, strlen('reconnection:')));
                if ($request?->status !== 'APPROVED' || Connection::query()->whereKey($order->connection_id)->value('status') !== 'DISCONNECTED') {
                    throw ValidationException::withMessages(['status' => 'Its reconnection request is no longer approved, or the water is already back on: this job cannot be reopened.']);
                }
            }
            if ($order->source !== null && WorkOrder::query()->open()->where('source', $order->source)->exists()) {
                throw ValidationException::withMessages(['status' => 'Another open job already covers this.']);
            }
            $order->update(['status' => 'OPEN', 'completed_at' => null, 'completed_by' => null]);
            ActivityLog::record('reopened', $order, [], 'Job reopened');

            return $order;
        });
    }

    /**
     * Close open jobs of a type on a connection because the work was recorded elsewhere (e.g. the
     * reconnection was confirmed). Returns how many were closed.
     */
    /** @param  string  $status  DONE when the work was done (a confirmed reconnection), CANCELLED when it is no longer needed */
    public function closeFor(int $connectionId, string $type, string $outcome, User $actor, string $status = 'DONE'): int
    {
        $closed = 0;
        WorkOrder::query()->open()->where('connection_id', $connectionId)->where('type', $type)->get()
            ->each(function (WorkOrder $order) use ($outcome, $actor, $status, &$closed) {
                $order->update(['status' => $status, 'outcome' => $outcome, 'completed_at' => now(), 'completed_by' => $actor->id]);
                ActivityLog::record($status === 'DONE' ? 'completed' : 'cancelled', $order, [], $order->number().($status === 'DONE' ? ' done: ' : ' cancelled: ').$outcome);
                $closed++;
            });

        return $closed;
    }

    private function close(WorkOrder $order, string $status, string $outcome, User $actor, ?string $photoPath = null): WorkOrder
    {
        return DB::transaction(function () use ($order, $status, $outcome, $actor, $photoPath) {
            $actor = Staff::admin($actor);
            $order = WorkOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (! $order->isOpen()) {
                throw ValidationException::withMessages(['outcome' => 'This job is already closed.']);
            }
            $order->update(['status' => $status, 'outcome' => $outcome, 'completed_at' => now(), 'completed_by' => $actor->id]
                + ($photoPath !== null ? ['photo_path' => $photoPath] : []));
            ActivityLog::record($status === 'DONE' ? 'completed' : 'cancelled', $order, [], $order->number().' '.($status === 'DONE' ? 'done' : 'cancelled').': '.$outcome);

            return $order;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validated(array $data): array
    {
        $type = (string) ($data['type'] ?? '');
        if (! array_key_exists($type, WorkOrder::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Choose what kind of job this is.']);
        }
        $priority = (string) ($data['priority'] ?? 'NORMAL');
        if (! array_key_exists($priority, WorkOrder::PRIORITIES)) {
            throw ValidationException::withMessages(['priority' => 'Choose a priority.']);
        }
        $connection = ! empty($data['connection_id']) ? Connection::query()->whereKey((int) $data['connection_id'])->firstOrFail() : null;
        $customerId = $connection !== null ? $connection->customer_id
            : (! empty($data['customer_id']) ? Customer::query()->whereKey((int) $data['customer_id'])->firstOrFail()->id : null);
        if ($connection && isset($data['customer_id']) && $data['customer_id'] && (int) $data['customer_id'] !== $connection->customer_id) {
            throw ValidationException::withMessages(['connection_id' => 'That connection belongs to another customer.']);
        }
        $title = trim((string) ($data['title'] ?? ''));
        $dueOn = filled($data['due_on'] ?? null) ? (string) $data['due_on'] : null;
        self::assertDueOn($dueOn);

        return [
            'type' => $type, 'priority' => $priority,
            'title' => mb_substr($title !== '' ? $title : WorkOrder::TYPES[$type], 0, 200),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'customer_id' => $customerId, 'connection_id' => $connection?->id,
            'zone' => $connection !== null && $connection->zone !== null ? $connection->zone : (filled($data['zone'] ?? null) ? Zone::ensure((string) $data['zone']) : null),
            'assignee' => filled($data['assignee'] ?? null) ? mb_substr(trim((string) $data['assignee']), 0, 100) : null,
            'due_on' => $dueOn ?? ($priority === 'URGENT' ? BusinessDate::today()->toDateString() : null),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function insert(array $data, User $actor, ?string $source): WorkOrder
    {
        $order = WorkOrder::query()->create($data + ['status' => 'OPEN', 'source' => $source, 'created_by' => $actor->id]);
        ActivityLog::record('created', $order, [], $order->number().' raised: '.$order->title);

        return $order;
    }
}

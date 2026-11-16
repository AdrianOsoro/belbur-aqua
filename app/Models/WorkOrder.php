<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A job: field work or a customer request, from open to done.
 *
 * @property string $type
 * @property string $status
 * @property string $priority
 * @property Carbon|null $due_on
 * @property Carbon|null $completed_at
 * @property-read Customer|null $customer field work such as a pipe repair has none
 */
class WorkOrder extends Model
{
    public const TYPES = [
        'LEAK' => 'Leak or burst',
        'NO_WATER' => 'No water',
        'LOW_PRESSURE' => 'Low pressure',
        'WATER_QUALITY' => 'Water quality complaint',
        'METER_FAULT' => 'Meter fault',
        'METER_CHECK' => 'Re-read or check meter',
        'BILLING_QUERY' => 'Billing query',
        'DISCONNECTION' => 'Disconnect supply',
        'RECONNECTION' => 'Reconnect supply',
        'INSTALLATION' => 'New connection installation',
        'TAMPERING' => 'Tampering or illegal connection',
        'MAINTENANCE' => 'Network or plant maintenance',
        'OTHER' => 'Other',
    ];

    public const OPEN_STATUSES = ['OPEN', 'IN_PROGRESS'];

    public const STATUSES = ['OPEN' => 'Open', 'IN_PROGRESS' => 'In progress', 'DONE' => 'Done', 'CANCELLED' => 'Cancelled'];

    public const PRIORITIES = ['URGENT' => 'Urgent', 'NORMAL' => 'Normal', 'LOW' => 'Low'];

    protected $fillable = [
        'type', 'status', 'priority', 'title', 'description', 'customer_id', 'connection_id', 'zone', 'assignee', 'due_on',
        'source', 'outcome', 'photo_path', 'created_by', 'completed_at', 'completed_by',
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'completed_at' => 'datetime'];
    }

    public function number(): string
    {
        return 'JOB-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function activityLabel(): string
    {
        return $this->number();
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN_STATUSES);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}

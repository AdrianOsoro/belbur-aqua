<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A meter reading taken back, with the bill it made, kept whole (ReadingReversalService).
 *
 * @property int $id
 * @property int $meter_reading_id the id the reading had
 * @property int|null $bill_id the id its bill had (null: a check reading, which makes no bill)
 * @property int $customer_id
 * @property int $connection_id
 * @property int $meter_installation_id
 * @property string $reading_purpose
 * @property Carbon $billing_period
 * @property Carbon $reading_date
 * @property numeric-string $reading_value
 * @property string|null $bill_number
 * @property numeric-string|null $total_charges
 * @property numeric-string $released_amount
 * @property bool $customer_texted
 * @property array<string, mixed> $snapshot
 * @property string $reason
 * @property int $reversed_by
 * @property Carbon $reversed_at
 */
class ReadingReversal extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'billing_period' => 'date',
            'reading_date' => 'date',
            'reading_value' => 'decimal:4',
            'total_charges' => 'decimal:2',
            'released_amount' => 'decimal:2',
            'customer_texted' => 'boolean',
            'snapshot' => 'array',
            'reversed_at' => 'datetime',
        ];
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
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}

<?php

namespace App\Models;

use App\Enums\BillStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $billing_period
 * @property Carbon $due_date
 * @property numeric-string $previous_reading
 * @property numeric-string $current_reading
 * @property numeric-string $consumption
 * @property numeric-string $rate_per_m3
 * @property numeric-string $consumption_charge
 * @property numeric-string $standing_fee
 * @property numeric-string $total_charges
 * @property numeric-string $minimum_top_up
 * @property numeric-string $levies_total
 * @property numeric-string|null $early_discount_amount
 * @property Carbon|null $early_discount_by
 * @property list<array{name: string, percent: numeric-string, amount: numeric-string}>|null $levies
 * @property list<array{from: numeric-string, to: numeric-string|null, m3: numeric-string, rate: numeric-string, charge: numeric-string}>|null $water_bands
 */
class Bill extends Model
{
    /** Statuses of a bill that still owes money; matches the bills_unpaid_due_date_idx partial index. */
    /** BillStatus::OPEN as strings, for queries. */
    public const OPEN_STATUSES = [BillStatus::Unpaid->value, BillStatus::PartiallyPaid->value];

    protected $fillable = [
        'bill_number',
        'connection_id',
        'meter_reading_id',
        'tariff_schedule_id',
        'billing_period',
        'previous_reading',
        'current_reading',
        'consumption',
        'rate_per_m3',
        'consumption_charge',
        'standing_fee',
        'months_covered',
        'total_charges',
        'due_date',
        'status',
        'water_bands',
        'minimum_top_up',
        'levies',
        'levies_total',
        'early_discount_amount',
        'early_discount_by',
    ];

    protected function casts(): array
    {
        return [
            'billing_period' => 'date',
            'due_date' => 'date',
            'previous_reading' => 'decimal:4',
            'current_reading' => 'decimal:4',
            'consumption' => 'decimal:4',
            'rate_per_m3' => 'decimal:2',
            'consumption_charge' => 'decimal:2',
            'standing_fee' => 'decimal:2',
            'total_charges' => 'decimal:2',
            // A stepped tariff's bands: [{from, to, m3, rate, charge}] (null on a whole-band bill).
            'water_bands' => 'array',
            'minimum_top_up' => 'decimal:2',
            // The tariff's levies it charged: [{name, percent, amount}] (null when the tariff had none).
            'levies' => 'array',
            'levies_total' => 'decimal:2',
            // The early payment discount it offers, and by when it must be paid in full to earn it (none: null).
            'early_discount_amount' => 'decimal:2',
            'early_discount_by' => 'date',
        ];
    }

    /** @return HasMany<BillRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(BillRevision::class);
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @return BelongsTo<MeterReading, $this> */
    public function meterReading(): BelongsTo
    {
        return $this->belongsTo(MeterReading::class);
    }

    /** @return BelongsTo<TariffSchedule, $this> */
    public function tariffSchedule(): BelongsTo
    {
        return $this->belongsTo(TariffSchedule::class);
    }
}

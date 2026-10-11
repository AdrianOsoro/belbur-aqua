<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property numeric-string $amount
 * @property Carbon $payment_date
 * @property string|null $operation_key
 * @property string|null $operation_payload_hash
 */
class ServiceFeePayment extends Model
{
    protected $fillable = [
        'service_fee_id',
        'amount',
        'payment_date',
        'method',
        'transaction_reference',
        'notes',
        'recorded_by',
        'operation_key',
        'operation_payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
        ];
    }

    /** @return BelongsTo<ServiceFee, $this> */
    public function serviceFee(): BelongsTo
    {
        return $this->belongsTo(ServiceFee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'recorded_by'
        );
    }
}

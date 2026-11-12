<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $due_date
 * @property numeric-string $amount
 */
class PaymentArrangementInstalment extends Model
{
    protected $fillable = ['payment_arrangement_id', 'sequence', 'due_date', 'amount', 'reminded_at'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'amount' => 'decimal:2', 'reminded_at' => 'datetime'];
    }

    /** @return BelongsTo<PaymentArrangement, $this> */
    public function arrangement(): BelongsTo
    {
        return $this->belongsTo(PaymentArrangement::class, 'payment_arrangement_id');
    }
}

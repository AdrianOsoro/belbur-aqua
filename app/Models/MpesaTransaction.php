<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An M-Pesa payment seen by the app, from a statement upload, a Safaricom notification (source C2B), a KCB one
 * (source KCB, App\Kcb) or the result of a prompt the app sent (source STK, App\Mpesa\PayPrompts).
 *
 * MATCHED: account number found a customer; waiting to be recorded.
 * NEEDS_REVIEW: no customer found, or held back by an administrator; assign it by hand.
 * RECORDED: recorded as a payment (payment_id). ALREADY_RECORDED: the receipt was entered before.
 * IGNORED: an administrator decided it is not a customer payment (note says why).
 *
 * @property int $id
 * @property string $source
 * @property int|null $import_id
 * @property int|null $source_row
 * @property string $trans_id
 * @property string|null $bank_reference the bank's own reference for it (KCB notifications, bank statements)
 * @property string|null $statement_code its M-Pesa code, found on a statement after KCB reported it without one
 * @property string $amount
 * @property Carbon $paid_at
 * @property string|null $account_reference
 * @property string|null $payer
 * @property string|null $paybill the Paybill it was paid to; null when not known (before two were possible)
 * @property string $status
 * @property int|null $customer_id
 * @property int|null $payment_id
 * @property string|null $note
 * @property array<string, mixed>|null $raw
 */
class MpesaTransaction extends Model
{
    public const MATCHED = 'MATCHED';

    public const NEEDS_REVIEW = 'NEEDS_REVIEW';

    public const RECORDED = 'RECORDED';

    public const ALREADY_RECORDED = 'ALREADY_RECORDED';

    public const IGNORED = 'IGNORED';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_at' => 'datetime', 'raw' => 'array', 'resolved_at' => 'datetime', 'mpesa_reversed_at' => 'datetime'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}

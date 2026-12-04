<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An "enter your M-Pesa PIN" prompt sent to a customer's phone (App\Mpesa\PayPrompts).
 *
 * PENDING: sent, no answer yet. PAID: M-Pesa says the customer paid (the payment itself is the linked
 * MpesaTransaction, filed and recorded like any M-Pesa payment). CANCELLED: the customer declined it.
 * FAILED: M-Pesa refused the request or the payment (wrong PIN, not enough money). TIMED_OUT: the phone could
 * not be reached, or no answer came in time.
 *
 * @property int $id
 * @property int $customer_id
 * @property string $amount
 * @property string $phone
 * @property string $account_reference
 * @property int|null $requested_by
 * @property string $status
 * @property string|null $merchant_request_id
 * @property string|null $checkout_request_id
 * @property string|null $result_code
 * @property string|null $result_desc
 * @property string|null $mpesa_receipt
 * @property int|null $mpesa_transaction_id
 * @property Carbon|null $callback_received_at
 * @property Carbon|null $last_queried_at
 * @property int $query_attempts
 * @property Carbon|null $resolved_at
 * @property bool $unanswered_send
 * @property Carbon $created_at
 */
class MpesaPrompt extends Model
{
    public const PENDING = 'PENDING';

    public const PAID = 'PAID';

    public const CANCELLED = 'CANCELLED';

    public const FAILED = 'FAILED';

    public const TIMED_OUT = 'TIMED_OUT';

    /** Staff-facing label and badge colour of each status. */
    public const LABELS = [
        self::PENDING => ['Waiting for the customer', 'amber'],
        self::PAID => ['Paid', 'green'],
        self::CANCELLED => ['Cancelled by the customer', 'zinc'],
        self::FAILED => ['Not paid', 'red'],
        self::TIMED_OUT => ['No answer', 'zinc'],
    ];

    protected $guarded = ['id'];

    // timestamptz columns written with their offset, never read in the database session's time zone.
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'callback_received_at' => 'datetime',
            'last_queried_at' => 'datetime',
            'resolved_at' => 'datetime',
            'unanswered_send' => 'boolean',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<MpesaTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(MpesaTransaction::class, 'mpesa_transaction_id');
    }

    /**
     * Staff-facing label and badge colour of this prompt. Paid by Safaricom's status query alone, the payment is not
     * recorded until its receipt arrives, so it does not say just "Paid" until a payment is linked.
     *
     * @return array{0: string, 1: string}
     */
    public function label(): array
    {
        if ($this->status === self::PAID && $this->mpesa_transaction_id === null) {
            return ['Paid, waiting for the M-Pesa receipt', 'amber'];
        }
        if ($this->status === self::FAILED && $this->unanswered_send) {
            return ['No answer from M-Pesa', 'amber'];
        }

        return self::LABELS[$this->status];
    }

    /** The number as staff read it: 0712 345 678. */
    public function phoneForDisplay(): string
    {
        return '0'.substr($this->phone, 3);
    }
}

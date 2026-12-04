<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A write-off, refund, payment reversal or move, or a bank payment recorded from a statement line, above the
 * approval threshold, waiting for the other administrator (see ApprovalService).
 *
 * @property int $id
 * @property string $kind
 * @property int $customer_id
 * @property int|null $payment_id
 * @property int|null $bank_statement_line_id
 * @property numeric-string $amount
 * @property array<string, mixed> $payload
 * @property string $reason
 * @property int $requested_by
 * @property string $status
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property string|null $result
 * @property Carbon $created_at
 */
class ApprovalRequest extends Model
{
    public const PENDING = 'PENDING';

    public const KINDS = [
        'WRITE_OFF' => 'Write off debt',
        'REFUND' => 'Refund credit',
        'REVERSAL' => 'Reverse a payment',
        'TRANSFER' => 'Move a payment to another customer',
        'BANK_PAYMENT' => 'Record a bank payment from the statement',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'payload' => 'array', 'decided_at' => 'datetime'];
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

    /** @return BelongsTo<BankStatementLine, $this> */
    public function bankLine(): BelongsTo
    {
        return $this->belongsTo(BankStatementLine::class, 'bank_statement_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function label(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}

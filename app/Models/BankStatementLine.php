<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A line of a bank statement, kept once however many statements show it. amount: money in positive, money out
 * negative. A cash deposit or payment staff confirmed as this line's (or recorded from it) is linked here.
 *
 * @property int $id
 * @property int $bank_account_id
 * @property int $import_id
 * @property int $position
 * @property int $source_row
 * @property Carbon $posted_on
 * @property Carbon|null $value_date
 * @property string $description
 * @property string|null $reference
 * @property string $reference_key
 * @property numeric-string $amount
 * @property numeric-string $balance
 * @property string $kind CREDIT | INTEREST | DEBIT | CHARGE
 * @property int|null $cash_deposit_id
 * @property int|null $payment_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 */
class BankStatementLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['posted_on' => 'date', 'value_date' => 'date', 'amount' => 'decimal:2', 'balance' => 'decimal:2', 'confirmed_at' => 'datetime'];
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}

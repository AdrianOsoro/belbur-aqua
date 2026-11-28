<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money spent by the business (see ExpenseService). Cancelled with a reason, never deleted.
 *
 * @property int $id
 * @property Carbon $spent_on
 * @property int $expense_category_id
 * @property numeric-string $amount
 * @property string|null $paid_by
 * @property string|null $payee
 * @property string|null $reference
 * @property string|null $notes
 * @property int|null $plant_log_entry_id
 * @property int $recorded_by
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 */
class Expense extends Model
{
    use LogsActivity;

    /** How an expense can be paid, as payments are received. */
    public const PAID_BY = ['CASH' => 'Cash', 'MPESA' => 'M-Pesa', 'BANK' => 'Bank', 'OTHER' => 'Other'];

    protected $fillable = ['spent_on', 'expense_category_id', 'amount', 'paid_by', 'payee', 'reference', 'notes', 'plant_log_entry_id', 'recorded_by'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'amount' => 'decimal:2', 'cancelled_at' => 'datetime'];
    }

    /** @param  Builder<Expense>  $query */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<PlantLogEntry, $this> */
    public function plantLogEntry(): BelongsTo
    {
        return $this->belongsTo(PlantLogEntry::class);
    }

    public static function paidByLabel(?string $paidBy): string
    {
        return $paidBy === null ? 'Not recorded' : (self::PAID_BY[$paidBy] ?? ucfirst(strtolower($paidBy)));
    }
}

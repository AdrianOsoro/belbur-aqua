<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PlantLogEntry;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money going out. Any one active administrator records an expense (the owners decided on 19 Nov 2026 that no
 * second approval is needed) and can cancel one with a reason; nothing is deleted.
 */
class ExpenseService
{
    /** How many days apart two entries of the same cost can be and still look like one (a bill logged when paid). */
    private const SAME_COST_DAYS = 7;

    /** @param  array{payee?: string|null, reference?: string|null, notes?: string|null}  $details */
    public function record(CarbonInterface $date, int $categoryId, string $amount, ?string $paidBy, array $details, User $actor): Expense
    {
        $amount = $this->amount($amount);
        $this->checkDate($date);
        if ($paidBy === null || ! array_key_exists($paidBy, Expense::PAID_BY)) {
            throw ValidationException::withMessages(['paidBy' => 'Choose how it was paid.']);
        }
        $clean = fn (?string $text, int $length): ?string => filled($text) ? mb_substr(trim((string) $text), 0, $length) : null;

        return DB::transaction(function () use ($date, $categoryId, $amount, $paidBy, $details, $actor, $clean): Expense {
            $actor = Staff::admin($actor);
            $category = ExpenseCategory::query()->whereKey($categoryId)->where('active', true)->first();
            if ($category === null) {
                throw ValidationException::withMessages(['categoryId' => 'Choose what the money was spent on.']);
            }
            // A double-click, or two administrators entering the same receipt, recorded it twice: the same day,
            // category, amount and payee within ten minutes is refused.
            DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-expenses'))");
            $payee = $clean($details['payee'] ?? null, 120);
            $twin = Expense::query()->standing()->where('spent_on', $date->toDateString())->where('expense_category_id', $category->id)
                ->where('amount', $amount)->where('payee', $payee)->where('created_at', '>=', now()->subMinutes(10))->exists();
            if ($twin) {
                throw ValidationException::withMessages(['amount' => 'The same expense was recorded a moment ago (perhaps by another administrator). It is not added twice.']);
            }

            return Expense::query()->create([
                'spent_on' => $date->toDateString(), 'expense_category_id' => $category->id, 'amount' => $amount, 'paid_by' => $paidBy,
                'payee' => $payee, 'reference' => $clean($details['reference'] ?? null, 60), 'notes' => $clean($details['notes'] ?? null, 500),
                'recorded_by' => $actor->id,
            ]);
        });
    }

    /**
     * A cost logged in the plant log, recorded as an expense in its category so it is typed once. Runs inside the
     * plant log's own transaction. A measure without a category, or a zero cost, records nothing.
     */
    public function recordFromPlantLog(PlantLogEntry $entry): ?Expense
    {
        $category = ExpenseCategory::query()->where('plant_measure', $entry->measure)->first();
        $amount = Decimal::normalize((string) $entry->value);
        if ($category === null || Decimal::compare($amount, '0') <= 0) {
            return null;
        }

        return Expense::query()->create([
            'spent_on' => $entry->logged_on->toDateString(), 'expense_category_id' => $category->id, 'amount' => $amount,
            'notes' => $entry->notes, 'plant_log_entry_id' => $entry->id, 'recorded_by' => $entry->recorded_by,
        ]);
    }

    /**
     * Costs entered on the other page that this one may repeat: the same category and amount within a week. The
     * same electricity bill typed in the plant log and on the Expenses page counted twice. Only a warning, never a
     * refusal: two token purchases of the same amount in a week are normal.
     *
     * @return Collection<int, Expense>
     */
    public function onTheOtherPage(CarbonInterface $date, int $categoryId, string $amount, bool $enteringInPlantLog): Collection
    {
        return Expense::query()->standing()->with(['category:id,name', 'recorder:id,name'])
            ->where('expense_category_id', $categoryId)->where('amount', $amount)
            ->whereBetween('spent_on', [$date->copy()->subDays(self::SAME_COST_DAYS)->toDateString(), $date->copy()->addDays(self::SAME_COST_DAYS)->toDateString()])
            ->when($enteringInPlantLog, fn ($query) => $query->whereNull('plant_log_entry_id'), fn ($query) => $query->whereNotNull('plant_log_entry_id'))
            ->orderByDesc('spent_on')->orderByDesc('id')->limit(5)->get();
    }

    public function cancel(Expense $expense, string $reason, User $actor): Expense
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['cancelReason' => 'Say why it is being cancelled.']);
        }

        return DB::transaction(function () use ($expense, $reason, $actor): Expense {
            $actor = Staff::admin($actor);
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($expense->cancelled_at !== null) {
                throw ValidationException::withMessages(['cancelReason' => 'This expense was already cancelled.']);
            }
            $expense->forceFill(['cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => mb_substr($reason, 0, 500)])->save();

            return $expense;
        });
    }

    /** A new category, or a hidden one of the same name shown again. */
    public function addCategory(string $name, User $actor): ExpenseCategory
    {
        $name = preg_replace('/\s+/', ' ', trim($name)) ?? '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['newCategory' => 'Give the category a name of 2 to 60 characters.']);
        }

        return DB::transaction(function () use ($name, $actor): ExpenseCategory {
            $actor = Staff::admin($actor);
            $existing = ExpenseCategory::query()->whereRaw('lower(name) = lower(?)', [$name])->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->active) {
                    throw ValidationException::withMessages(['newCategory' => 'There is already a category called '.$existing->name.'.']);
                }
                $existing->update(['active' => true]);

                return $existing;
            }

            return ExpenseCategory::query()->create(['name' => $name, 'active' => true, 'created_by' => $actor->id]);
        });
    }

    /** Hide a category from the list (its past expenses stay), or show it again. */
    public function setCategoryActive(ExpenseCategory $category, bool $active, User $actor): void
    {
        Staff::admin($actor);
        if (! $active && $category->plant_measure !== null) {
            throw ValidationException::withMessages(['categories' => $category->name.' is filled from the plant log, so it stays.']);
        }
        $category->update(['active' => $active]);
    }

    private function amount(string $amount): string
    {
        $amount = Decimal::fromMoneyInput($amount);
        if ($amount === null) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount in shillings, such as 12,000 or 12000.50.']);
        }
        if (Decimal::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        return $amount;
    }

    private function checkDate(CarbonInterface $date): void
    {
        if (BusinessDate::isFuture($date)) {
            throw ValidationException::withMessages(['spentOn' => 'The date cannot be in the future.']);
        }
        if (BusinessDate::isLongAgo($date)) {
            throw ValidationException::withMessages(['spentOn' => 'The date '.BusinessDate::LONG_AGO_MESSAGE]);
        }
    }
}

<?php

namespace App\Services;

use App\Models\ExpenseCategory;
use App\Models\User;
use App\Models\WasrebFigure;
use App\Support\Decimal;
use App\Support\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What an administrator tells the WASREB report that the app cannot know: the figures it does not hold, for a
 * financial year, and which expense categories are staff costs or not O&M at all. Each change is in the activity
 * log (both models log their changes, with before and after values) and the figure keeps who recorded it last.
 */
final class WasrebFigures
{
    /** Record (or correct) a figure for a financial year. An empty value removes it, so the report says it is missing. */
    public function record(int $year, string $figure, string $value, ?string $note, User $actor): ?WasrebFigure
    {
        $actor = Staff::admin($actor);
        $definition = WasrebFigure::FIGURES[$figure] ?? null;
        if ($definition === null) {
            throw ValidationException::withMessages(['figure' => 'That is not a figure the report uses.']);
        }
        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => 'Choose a financial year.']);
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'Keep the note under 500 characters.']);
        }
        $text = str_replace([',', ' ', "\u{00A0}"], '', trim($value));

        return DB::transaction(function () use ($year, $figure, $definition, $text, $note, $actor): ?WasrebFigure {
            $existing = WasrebFigure::query()->where('financial_year', $year)->where('figure', $figure)->lockForUpdate()->first();
            if ($text === '') {
                // Deleting is logged too (LogsActivity), so the figure that was there stays on record.
                $existing?->delete();

                return null;
            }
            $pattern = $definition['whole'] ? '/\A\d{1,10}\z/' : '/\A\d{1,10}(\.\d{1,2})?\z/';
            if (preg_match($pattern, $text) !== 1) {
                throw ValidationException::withMessages(['value' => $definition['whole'] ? 'Enter a whole number, such as 2,400.' : 'Enter a number, such as 4.5.']);
            }
            $attributes = ['value' => Decimal::normalize($text), 'note' => $note === '' ? null : $note, 'recorded_by' => $actor->id];
            if ($existing === null) {
                return WasrebFigure::query()->create(['financial_year' => $year, 'figure' => $figure] + $attributes);
            }
            $existing->update($attributes);

            return $existing;
        });
    }

    /** How a category counts in O&M cost: null (a running cost), STAFF or NOT_OM. */
    public function classify(ExpenseCategory $category, ?string $class, User $actor): void
    {
        Staff::admin($actor);
        $class = $class === '' ? null : $class;
        if ($class !== null && ! array_key_exists($class, ExpenseCategory::WASREB_CLASSES)) {
            throw ValidationException::withMessages(['class' => 'Choose how the category counts.']);
        }
        // The plant log's categories (electricity, fuel, chemicals, repairs) are what WASREB calls direct operating
        // and maintenance costs: they cannot be anything else.
        if ($class !== null && $category->plant_measure !== null) {
            throw ValidationException::withMessages(['class' => $category->name.' is a running cost from the plant log, so it always counts in O&M.']);
        }
        $category->update(['wasreb_class' => $class]);
    }
}

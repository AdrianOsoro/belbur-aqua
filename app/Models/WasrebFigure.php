<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A figure for the WASREB report that the app does not hold, entered by an administrator for a financial year
 * (App\Services\WasrebFigures). Changes are kept in the activity log with the before and after values.
 *
 * @property int $id
 * @property int $financial_year the year it starts in: 2026 is 2026/27
 * @property string $figure a key of WasrebFigure::FIGURES
 * @property numeric-string $value
 * @property string|null $note
 * @property int $recorded_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WasrebFigure extends Model
{
    use LogsActivity;

    /**
     * What can be entered: label, unit, whether it is a whole number, and why the report needs it.
     *
     * @var array<string, array{label: string, unit: string, whole: bool, help: string}>
     */
    public const FIGURES = [
        'population_service_area' => ['label' => 'People living in the service area', 'unit' => 'people', 'whole' => true,
            'help' => 'From the census for the sub-locations you are licensed to serve. For water coverage.'],
        'household_size' => ['label' => 'People per household', 'unit' => 'people', 'whole' => false,
            'help' => 'The census average household size for the area. People served are the active connections times this. For water coverage.'],
        'staff' => ['label' => 'Staff at the end of the year', 'unit' => 'staff', 'whole' => true,
            'help' => 'Everyone employed, full or part time, including casuals. For staff per 1,000 connections.'],
        'chlorine_tests_planned' => ['label' => 'Residual chlorine tests planned for the year', 'unit' => 'tests', 'whole' => true,
            'help' => 'As in your approved water quality monitoring plan. For drinking water quality.'],
        'bacteriological_tests_planned' => ['label' => 'Bacteriological (E. coli) tests planned for the year', 'unit' => 'tests', 'whole' => true,
            'help' => 'As in your approved water quality monitoring plan. For drinking water quality.'],
    ];

    protected $fillable = ['financial_year', 'figure', 'value', 'note', 'recorded_by'];

    protected function casts(): array
    {
        return ['financial_year' => 'integer', 'value' => 'decimal:2'];
    }

    public function activityLabel(): string
    {
        return (self::FIGURES[$this->figure]['label'] ?? $this->figure).', '.$this->financial_year.'/'.substr((string) ($this->financial_year + 1), 2);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

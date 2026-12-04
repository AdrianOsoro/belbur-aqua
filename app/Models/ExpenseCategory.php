<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What money is spent on: the plant log's running costs (electricity, fuel, chemicals, repairs) and the
 * categories administrators add (salaries, SMS, hosting and so on). A category is hidden, not deleted.
 *
 * @property int $id
 * @property string $name
 * @property string|null $plant_measure
 * @property bool $active
 * @property int|null $created_by
 * @property string|null $wasreb_class how it counts in the WASREB report's O&M cost: null running cost, STAFF personnel, NOT_OM left out
 * @property Carbon $created_at
 */
class ExpenseCategory extends Model
{
    use LogsActivity;

    /** How a category can count in the WASREB report's operation and maintenance (O&M) cost (null: a running cost). */
    public const WASREB_CLASSES = ['STAFF' => 'Staff costs (personnel)', 'NOT_OM' => 'Not O&M (assets bought, loan repayments)'];

    protected $fillable = ['name', 'plant_measure', 'active', 'created_by', 'wasreb_class'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}

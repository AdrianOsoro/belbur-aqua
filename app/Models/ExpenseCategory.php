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
 * @property Carbon $created_at
 */
class ExpenseCategory extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'plant_measure', 'active', 'created_by'];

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

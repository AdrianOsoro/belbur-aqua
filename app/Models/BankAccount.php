<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bank account of the business whose statements are imported (see BankStatementService).
 *
 * @property int $id
 * @property string $name
 * @property string|null $bank
 * @property string|null $account_number
 * @property array<string, string|null>|null $column_mapping the columns chosen once for a layout the app does not know
 */
class BankAccount extends Model
{
    protected $fillable = ['name', 'bank', 'account_number', 'column_mapping'];

    protected function casts(): array
    {
        return ['column_mapping' => 'array'];
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    /** @return HasMany<BankStatementImport, $this> */
    public function imports(): HasMany
    {
        return $this->hasMany(BankStatementImport::class);
    }
}

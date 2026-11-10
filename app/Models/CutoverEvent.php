<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $customer_id
 * @property int|null $meter_installation_id
 * @property string $type
 * @property numeric-string|null $previous_value
 * @property numeric-string $confirmed_value
 * @property int|null $account_adjustment_id
 * @property int $recorded_by
 * @property Carbon $created_at
 */
class CutoverEvent extends Model
{
    public const UPDATED_AT = null;

    public const OPENING_READING = 'OPENING_READING';

    public const OPENING_BALANCE = 'OPENING_BALANCE';

    protected $fillable = [
        'customer_id', 'meter_installation_id', 'type', 'previous_value', 'confirmed_value',
        'account_adjustment_id', 'reason', 'recorded_by',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

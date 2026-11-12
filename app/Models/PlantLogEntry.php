<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $logged_on
 * @property string $measure
 * @property numeric-string $value
 */
class PlantLogEntry extends Model
{
    /**
     * What can be logged: label, unit, group, and for water quality the acceptable range (Kenya's drinking
     * water standard KS EAS 12 / WHO guidance for treated piped water).
     *
     * @var array<string, array{label: string, unit: string, group: string, min?: float, max?: float}>
     */
    public const MEASURES = [
        'PUMP_HOURS' => ['label' => 'Pump running hours', 'unit' => 'h', 'group' => 'running'],
        'TANK_LEVEL' => ['label' => 'Tank level', 'unit' => '%', 'group' => 'running'],
        'POWER_KWH' => ['label' => 'Electricity used', 'unit' => 'kWh', 'group' => 'running'],
        'POWER_COST' => ['label' => 'Electricity bill or tokens', 'unit' => 'KES', 'group' => 'cost'],
        'FUEL_COST' => ['label' => 'Generator fuel', 'unit' => 'KES', 'group' => 'cost'],
        'CHEMICAL_KG' => ['label' => 'Chlorine and chemicals used', 'unit' => 'kg', 'group' => 'running'],
        'CHEMICAL_COST' => ['label' => 'Chlorine and chemicals bought', 'unit' => 'KES', 'group' => 'cost'],
        'REPAIR_COST' => ['label' => 'Repairs and parts', 'unit' => 'KES', 'group' => 'cost'],
        'CHLORINE_RESIDUAL' => ['label' => 'Free chlorine residual', 'unit' => 'mg/L', 'group' => 'quality', 'min' => 0.2, 'max' => 0.5],
        'TURBIDITY' => ['label' => 'Turbidity', 'unit' => 'NTU', 'group' => 'quality', 'max' => 5.0],
        'PH' => ['label' => 'pH', 'unit' => '', 'group' => 'quality', 'min' => 6.5, 'max' => 8.5],
        'E_COLI' => ['label' => 'E. coli per 100 mL', 'unit' => 'count', 'group' => 'quality', 'max' => 0.0],
    ];

    protected $fillable = ['logged_on', 'measure', 'value', 'source_meter_id', 'notes', 'recorded_by'];

    protected function casts(): array
    {
        return ['logged_on' => 'date', 'value' => 'decimal:4'];
    }

    /** @return array{label: string, unit: string, group: string, min?: float, max?: float}|null */
    public static function definition(string $measure): ?array
    {
        return self::MEASURES[$measure] ?? null;
    }

    /** For a water-quality test: whether the result is outside the acceptable range. */
    public function outOfRange(): bool
    {
        $measure = self::definition($this->measure);
        if ($measure === null || $measure['group'] !== 'quality') {
            return false;
        }
        $value = (float) $this->value;

        return (array_key_exists('min', $measure) && $value < $measure['min']) || (array_key_exists('max', $measure) && $value > $measure['max']);
    }

    /** @return BelongsTo<SourceMeter, $this> */
    public function sourceMeter(): BelongsTo
    {
        return $this->belongsTo(SourceMeter::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

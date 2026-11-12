<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class Meter extends Model
{
    use LogsActivity;

    protected $fillable = [
        'meter_number',
        'status',
        'notes',
    ];

    public const STATUSES = [
        'AVAILABLE' => 'In stock',
        'INSTALLED' => 'Installed',
        'FAULTY' => 'Faulty',
        'LOST' => 'Lost or stolen',
        'RETIRED' => 'Retired',
    ];

    /**
     * The meter to install with this number: one in stock (AVAILABLE) is taken, an unknown number is
     * registered. A meter already installed, faulty, lost or retired is refused. Call inside a transaction.
     */
    public static function takeForInstall(string $number, string $field = 'meterNumber'): self
    {
        $number = trim($number);
        if ($number === '' || mb_strlen($number) > 50) {
            throw ValidationException::withMessages([$field => 'Enter the meter number.']);
        }
        $meter = self::query()->where('meter_number', $number)->lockForUpdate()->first();
        if ($meter === null) {
            return self::query()->create(['meter_number' => $number, 'status' => 'INSTALLED']);
        }
        if ($meter->status !== 'AVAILABLE') {
            throw ValidationException::withMessages([$field => 'Meter '.$number.' is '.strtolower(self::STATUSES[$meter->status] ?? $meter->status).', so it cannot be installed.']);
        }
        $meter->update(['status' => 'INSTALLED']);

        return $meter;
    }

    /** Validation rule: a meter number that is new, or in stock. */
    public static function installableRule(): Unique
    {
        return Rule::unique('meters', 'meter_number')->where(fn ($query) => $query->where('status', '<>', 'AVAILABLE'));
    }

    /** @return HasMany<MeterInstallation, $this> */
    public function installations(): HasMany
    {
        return $this->hasMany(MeterInstallation::class);
    }
}

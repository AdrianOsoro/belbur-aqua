<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\MeterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class Meter extends Model
{
    /** @use HasFactory<MeterFactory> */
    use HasFactory, LogsActivity;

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
    public static function takeForInstall(string $number, string $field = 'meterNumber', ?CarbonInterface $installedOn = null): self
    {
        $number = self::clean($number);
        if ($number === '' || mb_strlen($number) > 50) {
            throw ValidationException::withMessages([$field => 'Enter the meter number.']);
        }
        // The same meter typed another way ("2310 3112", "023103112") is the one already registered, as the
        // import compares them (else one physical meter got two records).
        $meter = self::query()->where('meter_number', $number)->lockForUpdate()->first()
            ?? self::query()->whereRaw(self::KEY_SQL.' = ?', [self::key($number)])->orderBy('id')->lockForUpdate()->first();
        if ($meter === null) {
            return self::query()->create(['meter_number' => $number, 'status' => 'INSTALLED']);
        }
        // Back in stock from another connection: not fitted here before it came off there (one meter on two
        // connections at once, each billed for the same water).
        $removed = $installedOn !== null && $meter->status === 'AVAILABLE' ? MeterInstallation::query()->where('meter_id', $meter->id)->max('removed_at') : null;
        if ($removed !== null && $installedOn->toDateString() < substr((string) $removed, 0, 10)) {
            throw ValidationException::withMessages([$field => 'Meter '.$meter->meter_number.' was on another connection until '.CarbonImmutable::parse((string) $removed)->format('j M Y')
                .': it cannot be fitted here before then. Check the date, or use another meter.']);
        }
        if ($meter->status !== 'AVAILABLE') {
            throw ValidationException::withMessages([$field => 'Meter '.$meter->meter_number.' is '.strtolower(self::STATUSES[$meter->status] ?? $meter->status).', so it cannot be installed.']);
        }
        $meter->update(['status' => 'INSTALLED']);

        return $meter;
    }

    /** How a meter number is compared, in SQL: no spaces or case, and leading zeros ignored when all digits. */
    public const KEY_SQL = "CASE WHEN REGEXP_REPLACE(UPPER(meter_number), '\\s', '', 'g') ~ '^[0-9]+$' THEN COALESCE(NULLIF(LTRIM(REGEXP_REPLACE(UPPER(meter_number), '\\s', '', 'g'), '0'), ''), '0') ELSE REGEXP_REPLACE(UPPER(meter_number), '\\s', '', 'g') END";

    /** A meter number as stored: no spaces, upper case ("ab 77" is AB77). */
    public static function clean(string $number): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $number));
    }

    /** A meter number as compared ("2310 3325", "023103325" and 23103325 are one meter). */
    public static function key(string $number): string
    {
        $number = self::clean($number);

        return ctype_digit($number) ? (ltrim($number, '0') ?: '0') : $number;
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

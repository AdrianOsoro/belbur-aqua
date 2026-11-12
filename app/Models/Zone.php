<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An area of the network. Connections name their zone; the walk list follows sort_order.
 *
 * @property string $name
 * @property int $sort_order
 */
class Zone extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'sort_order'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    /** Collapse spaces; empty means no zone. */
    public static function clean(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? null : $name;
    }

    /**
     * The zone's name as stored, matching an existing zone regardless of case and spacing, creating the
     * zone if it is new (imports and older forms may name one not yet on the list).
     */
    public static function ensure(?string $name): ?string
    {
        $name = self::clean($name);
        if ($name === null) {
            return null;
        }
        $existing = self::query()->whereRaw('LOWER(name) = LOWER(?)', [$name])->value('name');
        if ($existing !== null) {
            return $existing;
        }

        return self::query()->firstOrCreate(['name' => $name], ['sort_order' => ((int) self::query()->max('sort_order')) + 10])->name;
    }

    /** @return list<string> zone names in walk-list order */
    public static function names(): array
    {
        return array_values(array_map('strval', self::query()->orderBy('sort_order')->orderBy('name')->pluck('name')->all()));
    }

    /** @return HasMany<Connection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'zone', 'name');
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One of the scheme's own meters (borehole, domestic homestead, and a bulk supply meter on each line out of the tanks).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $description
 * @property numeric-string $opening_reading
 * @property Carbon|null $installed_on
 * @property int $sort_order
 * @property list<string>|null $zones a bulk supply meter's zones: whose bills its water is compared with
 */
class SourceMeter extends Model
{
    use LogsActivity;

    public const EXTRACTION = 'EXTRACTION';

    public const DOMESTIC = 'DOMESTIC';

    /** The Gichobo / Ng'ondu line. */
    public const BULK_SUPPLY = 'BULK_SUPPLY';

    /** The Belbur / Kikapu line. */
    public const BULK_SUPPLY_2 = 'BULK_SUPPLY_2';

    public const BULK = [self::BULK_SUPPLY, self::BULK_SUPPLY_2];

    protected $fillable = ['opening_reading', 'installed_on'];

    protected function casts(): array
    {
        return ['installed_on' => 'date', 'zones' => 'array'];
    }

    /** @return HasMany<SourceReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(SourceReading::class);
    }
}

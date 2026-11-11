<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One of the scheme's own meters (borehole, domestic homestead, bulk supply).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $description
 * @property numeric-string $opening_reading
 * @property Carbon|null $installed_on
 * @property int $sort_order
 */
class SourceMeter extends Model
{
    use LogsActivity;

    public const EXTRACTION = 'EXTRACTION';

    public const DOMESTIC = 'DOMESTIC';

    public const BULK_SUPPLY = 'BULK_SUPPLY';

    protected $fillable = ['opening_reading', 'installed_on'];

    protected function casts(): array
    {
        return ['installed_on' => 'date'];
    }

    /** @return HasMany<SourceReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(SourceReading::class);
    }
}

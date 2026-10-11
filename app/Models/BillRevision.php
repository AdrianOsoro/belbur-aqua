<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillRevision extends Model
{
    protected $fillable = ['bill_id', 'meter_reading_correction_id', 'before', 'after'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** @return BelongsTo<MeterReadingCorrection, $this> */
    public function meterReadingCorrection(): BelongsTo
    {
        return $this->belongsTo(MeterReadingCorrection::class);
    }
}

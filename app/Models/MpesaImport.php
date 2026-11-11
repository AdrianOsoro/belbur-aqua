<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $file_name
 * @property int $uploaded_by
 * @property array<string, int>|null $summary
 */
class MpesaImport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['summary' => 'array'];
    }

    /** @return HasMany<MpesaTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(MpesaTransaction::class, 'import_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

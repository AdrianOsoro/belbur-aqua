<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $body
 * @property string $audience
 * @property string $audience_label
 * @property array<string, mixed>|null $audience_options
 * @property int $recipients
 * @property string $status
 * @property int $created_by
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class SmsCampaign extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['audience_options' => 'array', 'finished_at' => 'datetime', 'recipients' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

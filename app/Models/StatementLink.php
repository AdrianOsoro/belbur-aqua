<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A customer's own statement link (/s/<token>; App\Services\StatementLinks). Found by the token's SHA-256; the token
 * is kept encrypted with the app key, never in plain text, and never serialised.
 *
 * @property int $id
 * @property int $customer_id
 * @property string $token_hash
 * @property string $token
 * @property string $phone the customer's phone when made (StatementLinks::phoneKey)
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_reason
 * @property int|null $revoked_by
 * @property Carbon|null $last_opened_at
 * @property int $opens
 */
class StatementLink extends Model
{
    public const UPDATED_AT = null;

    /** Why a link stopped working, as staff read it on the customer's page. */
    public const REVOKED_REASONS = [
        'replaced' => 'replaced by a new link',
        'phone_changed' => 'the phone number changed',
        'turned_off' => 'turned off',
    ];

    /** Every column here is timestamptz: written with an explicit offset (BusinessDate::instant). */
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $guarded = ['id'];

    protected $hidden = ['token', 'token_hash', 'phone'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'created_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_opened_at' => 'datetime',
            'opens' => 'integer',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<StatementLinkView, $this> */
    public function views(): HasMany
    {
        return $this->hasMany(StatementLinkView::class);
    }
}

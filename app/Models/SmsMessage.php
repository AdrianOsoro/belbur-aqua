<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $customer_id
 * @property string $kind
 * @property string|null $subject
 * @property string|null $phone
 * @property string $body
 * @property string $status
 * @property string|null $provider_message_id
 * @property string|null $error
 * @property int $attempts
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 */
class SmsMessage extends Model
{
    /** Waiting for an administrator to review it (bill texts, see config sms.bill_review). */
    public const HELD = 'HELD';

    public const QUEUED = 'QUEUED';

    public const SENT = 'SENT';

    /** Africa's Talking confirmed it reached the phone. */
    public const DELIVERED = 'DELIVERED';

    public const LOGGED = 'LOGGED';

    public const FAILED = 'FAILED';

    /** Not attempted: no usable phone number. */
    public const SKIPPED = 'SKIPPED';

    public const KINDS = [
        'bill_issued' => 'Bill issued',
        'payment_received' => 'Payment received',
        'overdue_reminder' => 'Overdue reminder',
        'disconnection_warning' => 'Disconnection warning',
        'manual' => 'Sent by staff',
        'announcement' => 'Announcement',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime', 'sent_at' => 'datetime', 'edited_at' => 'datetime', 'attempts' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}

<?php

namespace App\Models;

use App\Sms\SkipReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $customer_id
 * @property-read Customer|null $customer staff alerts have none
 * @property string $kind
 * @property string|null $subject
 * @property string|null $phone
 * @property string $body
 * @property string $status
 * @property string|null $provider_message_id
 * @property string|null $error
 * @property string|null $subject_type what the subject is (subjectParts): bill, bill_correction, plan...
 * @property int|null $subject_id the id in the subject (a bill's id for bill and bill_correction)
 * @property string|null $skip_reason why it was not sent (SkipReason), when skipped
 * @property int $attempts
 * @property int|null $copy_of_id the text this one copies to the customer's second phone (Messenger::queueSecondPhone)
 * @property Carbon|null $overview_dismissed_at taken off the Overview's Today list by an administrator (still failed, still on Messages)
 * @property int|null $overview_dismissed_by
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SmsMessage extends Model
{
    /** Waiting for an administrator to review it (bill texts, see config sms.bill_review). */
    public const HELD = 'HELD';

    public const QUEUED = 'QUEUED';

    /** Claimed by one queue worker and being handed to Africa's Talking right now. */
    public const SENDING = 'SENDING';

    public const SENT = 'SENT';

    /**
     * Africa's Talking gave no clear answer (for example the connection dropped mid-request), so the text
     * may have reached the customer. Never re-sent automatically; an administrator decides.
     */
    public const UNCONFIRMED = 'UNCONFIRMED';

    /** Held back by the pause switch or the daily limit; an administrator sends it from Messages. */
    public const PAUSED = 'PAUSED';

    /** A SENDING message untouched this long was interrupted (a worker crash) and counts as unconfirmed. */
    public const STALE_SENDING_MINUTES = 10;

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
        'system_alert' => 'System alert to staff',
        // Shown on Messages with a label and a filter (they appeared as "missed_reading").
        'missed_reading' => 'Meter could not be read',
        'leak_alert' => 'Possible leak',
        'instalment_reminder' => 'Instalment reminder',
        'arrangement_agreed' => 'Payment plan agreed',
        'interruption_notice' => 'Supply interruption',
        'supply_restored' => 'Supply restored',
        'interruption_called_off' => 'Planned work called off',
        'self_service' => 'Reply to a customer text',
        // php artisan sms:check --send-test: one text to a staff test phone, to see the account really sends.
        'test' => 'Test text (sms:check)',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime', 'sent_at' => 'datetime', 'edited_at' => 'datetime', 'attempts' => 'integer'];
    }

    /** Statuses with labels, in the order administrators see them. */
    /**
     * The columns for a skipped text: its wording for staff, and why as a value (SkipReason) for the rules.
     *
     * @return array{status: string, error: string, skip_reason: string}
     */
    public static function skipped(string $error): array
    {
        return ['status' => self::SKIPPED, 'error' => $error, 'skip_reason' => SkipReason::fromError($error)->value];
    }

    /**
     * What a subject is about, for joins on ids: "bill:12" is [bill, 12], "bill:12:corrected:5" is
     * [bill_correction, 12] (bill 12's corrected text), "leak:bill:12" is [leak, 12] (about bill 12's use), "plan:3" is
     * [plan, 3]; [null, null] without a subject.
     *
     * @return array{0: string|null, 1: int|null}
     */
    public static function subjectParts(?string $subject): array
    {
        if ($subject === null || $subject === '') {
            return [null, null];
        }
        $parts = explode(':', $subject);
        if ($parts[0] === 'leak' && ($parts[1] ?? null) === 'bill' && ctype_digit($parts[2] ?? '')) {
            return ['leak', (int) $parts[2]];
        }
        $id = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : null;

        return [($parts[0] === 'bill' && ($parts[2] ?? null) === 'corrected') ? 'bill_correction' : mb_substr($parts[0], 0, 30), $id];
    }

    protected static function booted(): void
    {
        // Saved through the model (not a query update): keep the reason in step with the status and wording.
        static::saving(function (self $message): void {
            if ($message->isDirty('subject')) {
                [$message->subject_type, $message->subject_id] = self::subjectParts($message->subject);
            }
            if ($message->isDirty(['status', 'error'])) {
                $message->skip_reason = $message->status === self::SKIPPED ? SkipReason::fromError($message->error)->value : null;
            }
        });
    }

    public const STATUSES = [
        self::HELD => 'Waiting for approval',
        self::QUEUED => 'Waiting',
        self::SENDING => 'Sending',
        self::SENT => 'Sent',
        self::DELIVERED => 'Delivered',
        self::UNCONFIRMED => 'Not confirmed',
        self::PAUSED => 'Paused',
        self::LOGGED => 'Logged',
        self::FAILED => 'Failed',
        self::SKIPPED => 'Skipped',
    ];

    /** Kinds that also go to the customer's second phone: not a reply to the number that texted in, nor staff or test texts. */
    public const NOT_TO_SECOND_PHONE = ['self_service', 'system_alert', 'test'];

    /** Whether the text may have gone out without the app knowing: unconfirmed, or a send that was interrupted. */
    public function maybeSent(): bool
    {
        return $this->status === self::UNCONFIRMED
            || ($this->status === self::SENDING && $this->updated_at !== null && $this->updated_at->lt(now()->subMinutes(self::STALE_SENDING_MINUTES)));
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

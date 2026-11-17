<?php

namespace App\Sms;

use App\Models\SmsMessage;
use App\Models\User;
use App\Services\MeterRereadService;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Editing, skipping and approving bill texts that wait for review, for both screens that offer it (Messages →
 * Bill texts, and the billing run). Each screen passes the texts it shows ($held); the rules are the same.
 */
final class HeldBillTexts
{
    /** Saved over the text as it was when the box opened. */
    public const SAVED = 'saved';

    /** Not saved: the text changed meanwhile (the bill was corrected, or someone else edited it). */
    public const CHANGED = 'changed';

    /** Not saved: no longer waiting (sent or skipped by someone else). */
    public const GONE = 'gone';

    public const CHANGED_MESSAGE = 'Not saved: this text changed since you opened it (the bill was corrected, or someone else edited it). Open it again to see the new figures.';

    public const RESET_MESSAGE = 'The account changed since this text was edited: it shows today\'s figures now. Make your change again.';

    public function __construct(private readonly Messenger $messenger) {}

    /** @return list<mixed> validation rules for an edited text */
    public static function rules(): array
    {
        return ['required', 'string', 'max:'.Messenger::MAX_LENGTH, Messenger::partsRule()];
    }

    /**
     * Open a waiting text for editing, with today's figures unless it was edited since. Null when it is no longer
     * waiting.
     *
     * @param  Builder<SmsMessage>  $held
     * @return array{id: int, body: string, openedAt: string, reset: bool}|null reset: an old edit was dropped
     */
    public function open(Builder $held, int $id): ?array
    {
        $message = (clone $held)->find($id);
        if ($message === null) {
            return null;
        }
        $body = $this->messenger->refreshHeldBillText($message);

        return ['id' => $message->id, 'body' => $body, 'openedAt' => now()->toIso8601String(), 'reset' => $this->messenger->editReset];
    }

    /**
     * Save an edit, only over the text as it was when the box opened: a reading corrected meanwhile rebuilt it,
     * and saving put the old amounts back. Cleaned like every text (one curly apostrophe cost 5 SMS parts), and
     * dated when the box opened, so a payment while it was open is noticed.
     *
     * @param  Builder<SmsMessage>  $held
     * @return self::SAVED|self::CHANGED|self::GONE
     */
    public function save(User $actor, Builder $held, int $id, string $original, string $openedAt, string $body): string
    {
        Staff::admin($actor);
        $saved = (clone $held)->whereKey($id)->where('body', $original)
            ->update(['body' => Messenger::plain($body), 'edited_at' => $openedAt !== '' ? CarbonImmutable::parse($openedAt) : now()]);

        return match (true) {
            $saved > 0 => self::SAVED,
            (clone $held)->whereKey($id)->exists() => self::CHANGED,
            default => self::GONE,
        };
    }

    /**
     * Don't send this text. False when it was no longer waiting.
     *
     * @param  Builder<SmsMessage>  $held
     */
    public function skip(User $actor, Builder $held, int $id, string $where): bool
    {
        $actor = Staff::admin($actor);
        $subject = (clone $held)->whereKey($id)->value('subject');
        $skipped = (clone $held)->whereKey($id)->update(SmsMessage::skipped('Not sent: skipped by '.$actor->name.' when '.$where.'.')) > 0;
        if ($skipped) {
            app(MeterRereadService::class)->withdrawForSubject(is_string($subject) ? $subject : null, 'Not needed: the bill text was skipped.');
        }

        return $skipped;
    }

    /**
     * What approving means right now, said after "approved": not always sent (paused, test week, no provider).
     * $phone: one text's number, to say when test mode logs it rather than sends it.
     */
    public static function approvalOutcome(?string $phone = null): string
    {
        $hold = SendingControls::holdReason();

        return match (true) {
            $hold !== null => 'approved; not sent yet: '.lcfirst(Str::after($hold, 'Held: ')).' Once that changes, use Send paused texts on Messages.',
            $phone !== null && SendingControls::blockedByTestMode($phone, 'bill_issued') => 'approved and logged: test mode sends only to the test numbers.',
            $phone === null && (bool) config('sms.test_mode') => 'approved; test mode sends only to the test numbers, the others are logged.',
            config('sms.driver') !== 'africastalking' || blank(config('sms.africastalking.api_key')) => 'approved and logged: texts are not connected to Africa\'s Talking yet.',
            default => 'sent.',
        };
    }
}

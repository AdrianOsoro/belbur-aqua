<?php

namespace App\Sms;

use App\Jobs\SendSms;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\ActivityLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Records a customer message and queues it for sending once the surrounding transaction commits. */
final class Messenger
{
    /** Longest message, in characters (three SMS parts). */
    public const MAX_LENGTH = 459;

    /**
     * @param  string|null  $subject  what the message is about ("bill:12"); a subject is messaged once per kind
     */
    public function queue(Customer $customer, string $kind, string $body, ?string $subject = null, ?User $sentBy = null, bool $hold = false, ?string $toPhone = null): ?SmsMessage
    {
        // Normally the customer's main phone; a reply goes back to the number that texted in.
        $phone = PhoneNumber::kenyan($toPhone ?? $customer->phone);
        try {
            $message = DB::transaction(fn (): SmsMessage => SmsMessage::query()->create([
                'customer_id' => $customer->id, 'kind' => $kind, 'subject' => $subject,
                'phone' => $phone, 'body' => self::plain($body),
                'status' => $phone === null ? SmsMessage::SKIPPED : ($hold ? SmsMessage::HELD : SmsMessage::QUEUED),
                'error' => $phone === null ? 'No valid mobile number on the customer\'s account.' : null,
                'sent_by' => $sentBy?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null; // Already messaged about this.
        }
        if ($phone !== null && ! $hold) {
            SendSms::dispatch($message->id)->afterCommit();
        }

        return $message;
    }

    /**
     * A message body ready to send: typographic punctuation swapped for plain characters (one curly
     * apostrophe in a name made every part hold 70 characters instead of 160, doubling the cost), then
     * cut to the longest message.
     */
    public static function plain(string $body): string
    {
        $body = strtr(trim($body), ['’' => "'", '‘' => "'", '‚' => "'", '“' => '"', '”' => '"', '„' => '"',
            '–' => '-', '—' => '-', '…' => '...', "\u{00A0}" => ' ', '•' => '-', '×' => 'x']);

        return mb_substr($body, 0, self::MAX_LENGTH);
    }

    /** A message an administrator writes to one customer. Sent even if they opted out of announcements. */
    public function sendFromStaff(Customer $customer, string $body, User $author): SmsMessage
    {
        return $this->queue($customer, 'manual', $body, null, $author) ?? throw new \LogicException('A staff message has no subject and cannot be a duplicate.');
    }

    /**
     * Send held messages. A bill text nobody edited is rebuilt first, so it shows the account as it
     * stands now (a payment may have come in since the bill was issued).
     *
     * @param  iterable<SmsMessage>  $messages
     */
    public function release(iterable $messages): int
    {
        $sent = 0;
        foreach ($messages as $message) {
            if ($message->status !== SmsMessage::HELD) {
                continue;
            }
            // Each step is a conditional UPDATE on the row as it is now: a text another administrator just
            // skipped is not sent, and a text they just edited keeps their wording.
            $held = fn () => SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::HELD);
            $released = 0;
            if ($message->edited_at === null && $message->kind === 'bill_issued' && preg_match('/\Abill:(\d+)\z/', (string) $message->subject, $match) === 1
                && ($bill = Bill::query()->find((int) $match[1])) !== null) {
                $released = $held()->whereNull('edited_at')->update([
                    'status' => SmsMessage::QUEUED, 'body' => self::plain(app(CustomerNotifications::class)->billBody($bill)), 'updated_at' => now(),
                ]);
            }
            if ($released === 0) {
                $released = $held()->update(['status' => SmsMessage::QUEUED, 'updated_at' => now()]);
            }
            if ($released === 1) {
                SendSms::dispatch($message->id);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Send a failed message again. A message that may already have reached the customer (unconfirmed, or a
     * send that was interrupted) is only re-sent when an administrator says so, after checking Africa's Talking.
     *
     * @return bool whether it was queued
     */
    public function retry(SmsMessage $message, ?User $evenIfMaybeSentBy = null): bool
    {
        if ($message->phone === null) {
            return false;
        }
        if ($message->status === SmsMessage::FAILED) {
            SendSms::dispatch($message->id);

            return true;
        }
        if ($evenIfMaybeSentBy === null || ! $message->maybeSent()) {
            return false;
        }
        $requeued = DB::transaction(function () use ($message, $evenIfMaybeSentBy): bool {
            $requeued = SmsMessage::query()->whereKey($message->id)->where('status', $message->status)
                ->update(['status' => SmsMessage::QUEUED, 'updated_at' => now()]) === 1;
            $requeued && ActivityLog::record('text re-sent', $message, [], 'Sent a text again that may already have reached the customer (checked by '.$evenIfMaybeSentBy->name.').');

            return $requeued;
        });
        $requeued && SendSms::dispatch($message->id)->afterCommit();

        return $requeued;
    }

    /** Send every paused text (after the pause switch is turned off, or the next day under the daily limit). */
    public function resumePaused(): int
    {
        $resumed = 0;
        SmsMessage::query()->where('status', SmsMessage::PAUSED)->orderBy('id')->select('id')
            ->chunkById(500, function ($messages) use (&$resumed) {
                foreach ($messages as $message) {
                    if (SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::PAUSED)
                        ->update(['status' => SmsMessage::QUEUED, 'error' => null, 'updated_at' => now()]) === 1) {
                        SendSms::dispatch($message->id);
                        $resumed++;
                    }
                }
            });

        return $resumed;
    }
}

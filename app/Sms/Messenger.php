<?php

namespace App\Sms;

use App\Jobs\SendSms;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\AccountService;
use App\Support\ActivityLog;
use App\Support\Decimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Records a customer message and queues it for sending once the surrounding transaction commits. */
final class Messenger
{
    /** Longest message, in characters (three SMS parts). */
    public const MAX_LENGTH = 459;

    /** A bill text still waiting after this many days is out of date and is skipped, not sent. */
    public const BILL_TEXT_MAX_AGE_DAYS = 45;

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
    public static function plain(string $body, bool $cut = true): string
    {
        $body = strtr(trim($body), ['’' => "'", '‘' => "'", '‚' => "'", '“' => '"', '”' => '"', '„' => '"',
            '–' => '-', '—' => '-', '…' => '...', "\u{00A0}" => ' ', '•' => '-', '×' => 'x',
            // Not in the SMS alphabet either: one "m³" in an interruption notice made 106 texts cost 4 parts each.
            '³' => '3', '²' => '2', '°' => ' deg', '`' => "'", '´' => "'"]);

        return $cut ? mb_substr($body, 0, self::MAX_LENGTH) : $body;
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
            if ($message->status === SmsMessage::HELD && $this->sendWaiting($message, SmsMessage::HELD)) {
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
        SmsMessage::query()->where('status', SmsMessage::PAUSED)->orderBy('id')
            ->chunkById(500, function ($messages) use (&$resumed) {
                foreach ($messages as $message) {
                    if ($this->sendWaiting($message, SmsMessage::PAUSED)) {
                        $resumed++;
                    }
                }
            });

        return $resumed;
    }

    /**
     * Send a text that has been waiting (held for review, or paused), as things stand now. It goes to the
     * customer's current phone (a corrected number used to be ignored), an unedited bill text is rebuilt
     * with today's account, and a text that is out of date is skipped instead of sent: weeks-old bill texts
     * ("Send all" once offered June to September in one go), a reminder for a debt since paid.
     * Each step is a conditional UPDATE on the row as it is now, so a text another administrator just
     * skipped is not sent, and one they just edited keeps their wording.
     */
    private function sendWaiting(SmsMessage $message, string $from): bool
    {
        $waiting = fn () => SmsMessage::query()->whereKey($message->id)->where('status', $from);
        if (($reason = $this->outOfDate($message, $from)) !== null) {
            $waiting()->update(['status' => SmsMessage::SKIPPED, 'error' => $reason, 'updated_at' => now()]);

            return false;
        }
        $changes = ['status' => SmsMessage::QUEUED, 'error' => null, 'updated_at' => now()];
        if (! in_array($message->kind, ['self_service', 'system_alert'], true) && $message->customer !== null) {
            $phone = PhoneNumber::kenyan($message->customer->phone);
            if ($phone === null) {
                $waiting()->update(['status' => SmsMessage::SKIPPED, 'error' => 'No valid mobile number on the customer\'s account.', 'updated_at' => now()]);

                return false;
            }
            $changes['phone'] = $phone;
        }
        $released = 0;
        if ($message->edited_at === null && ($bill = $this->billOf($message)) !== null) {
            $released = $waiting()->whereNull('edited_at')->update($changes + ['body' => self::plain(app(CustomerNotifications::class)->billBody($bill))]);
        }
        if ($released === 0) {
            $released = $waiting()->update($changes);
        }
        if ($released === 1) {
            SendSms::dispatch($message->id);
        }

        return $released === 1;
    }

    /** Why a waiting text should no longer be sent, or null. */
    private function outOfDate(SmsMessage $message, string $from): ?string
    {
        $customer = $message->customer;
        if ($customer !== null && $customer->status !== 'ACTIVE' && $message->kind !== 'system_alert') {
            return 'Not sent: the customer is no longer active.';
        }
        if ($message->kind === 'bill_issued') {
            $bill = $this->billOf($message);
            if ($bill === null) {
                return 'Not sent: the bill no longer exists.';
            }
            if (Bill::query()->where('connection_id', $bill->connection_id)->where('billing_period', '>', $bill->billing_period)->where('status', '!=', 'VOID')->exists()) {
                return 'Not sent: out of date, a later bill has been issued.';
            }
            if ($bill->created_at !== null && $bill->created_at->lt(now()->subDays(self::BILL_TEXT_MAX_AGE_DAYS))) {
                return 'Not sent: out of date, the bill was issued more than '.self::BILL_TEXT_MAX_AGE_DAYS.' days ago.';
            }
        }
        // A paused receipt or reminder is only worth sending soon after it was written.
        if ($from === SmsMessage::PAUSED && in_array($message->kind, ['payment_received', 'overdue_reminder', 'disconnection_warning', 'instalment_reminder', 'arrangement_agreed'], true)) {
            if ($message->created_at !== null && $message->created_at->lt(now()->subDays(2))) {
                return 'Not sent: out of date, it waited more than 2 days.';
            }
            if ($customer !== null && in_array($message->kind, ['overdue_reminder', 'disconnection_warning', 'instalment_reminder'], true)
                && Decimal::compare(app(AccountService::class)->accountBalance($customer), '0') <= 0) {
                return 'Not sent: the customer no longer owes anything.';
            }
        }

        return null;
    }

    private function billOf(SmsMessage $message): ?Bill
    {
        return $message->kind === 'bill_issued' && preg_match('/\Abill:(\d+)\z/', (string) $message->subject, $match) === 1
            ? Bill::query()->find((int) $match[1]) : null;
    }
}

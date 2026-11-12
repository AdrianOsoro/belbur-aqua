<?php

namespace App\Sms;

use App\Jobs\SendSms;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\SmsMessage;
use App\Models\User;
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
                'phone' => $phone, 'body' => mb_substr(trim($body), 0, self::MAX_LENGTH),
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
            if ($message->edited_at === null && $message->kind === 'bill_issued' && preg_match('/\Abill:(\d+)\z/', (string) $message->subject, $match) === 1
                && ($bill = Bill::query()->find((int) $match[1])) !== null) {
                $message->body = mb_substr(app(CustomerNotifications::class)->billBody($bill), 0, self::MAX_LENGTH);
            }
            $message->status = SmsMessage::QUEUED;
            $message->save();
            SendSms::dispatch($message->id);
            $sent++;
        }

        return $sent;
    }

    public function retry(SmsMessage $message): void
    {
        if ($message->status === SmsMessage::FAILED && $message->phone !== null) {
            SendSms::dispatch($message->id);
        }
    }
}

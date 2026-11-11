<?php

namespace App\Sms;

use App\Jobs\SendSms;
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
    public function queue(Customer $customer, string $kind, string $body, ?string $subject = null, ?User $sentBy = null): ?SmsMessage
    {
        $phone = PhoneNumber::kenyan($customer->phone);
        try {
            $message = DB::transaction(fn (): SmsMessage => SmsMessage::query()->create([
                'customer_id' => $customer->id, 'kind' => $kind, 'subject' => $subject,
                'phone' => $phone, 'body' => mb_substr(trim($body), 0, self::MAX_LENGTH),
                'status' => $phone === null ? SmsMessage::SKIPPED : SmsMessage::QUEUED,
                'error' => $phone === null ? 'No valid mobile number on the customer\'s account.' : null,
                'sent_by' => $sentBy?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null; // Already messaged about this.
        }
        if ($phone !== null) {
            SendSms::dispatch($message->id)->afterCommit();
        }

        return $message;
    }

    /** A message an administrator writes to one customer. Sent even if they opted out of announcements. */
    public function sendFromStaff(Customer $customer, string $body, User $author): SmsMessage
    {
        return $this->queue($customer, 'manual', $body, null, $author) ?? throw new \LogicException('A staff message has no subject and cannot be a duplicate.');
    }

    public function retry(SmsMessage $message): void
    {
        if ($message->status === SmsMessage::FAILED && $message->phone !== null) {
            SendSms::dispatch($message->id);
        }
    }
}

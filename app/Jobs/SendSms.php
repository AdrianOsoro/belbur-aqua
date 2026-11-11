<?php

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Sms\SmsGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one recorded message. Never re-sends a message that already went out. */
class SendSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $messageId) {}

    public function handle(SmsGateway $gateway): void
    {
        $message = SmsMessage::query()->find($this->messageId);
        if ($message === null || ! in_array($message->status, [SmsMessage::QUEUED, SmsMessage::FAILED], true) || $message->phone === null) {
            return;
        }
        $result = $gateway->send($message->phone, $message->body);
        $message->update([
            'status' => $result['status'],
            'provider_message_id' => $result['provider_message_id'] ?? null,
            'error' => $result['error'] ?? null,
            'attempts' => $message->attempts + 1,
            'sent_at' => $result['status'] === SmsMessage::FAILED ? null : now(),
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Sms\SendingControls;
use App\Sms\SmsGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one recorded message, at most once. The message is claimed (QUEUED/FAILED → SENDING) in a single
 * UPDATE, so two workers, a double click on "Try again" or a re-run job cannot both send it. Temporary
 * provider faults are retried after a pause; an unclear outcome is left UNCONFIRMED for a person to check.
 */
class SendSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds before the second and third attempts */
    public array $backoff = [60, 300];

    public function __construct(public int $messageId) {}

    public function handle(SmsGateway $gateway): void
    {
        $message = SmsMessage::query()->find($this->messageId);
        if ($message === null || $message->phone === null) {
            return;
        }

        // Test mode first: a text it holds back is LOGGED for good. Checked after the pause, such texts were
        // PAUSED instead, and "Send paused texts" later sent them for real, with weeks-old figures.
        if (SendingControls::blockedByTestMode($message->phone, $message->kind)) {
            SmsMessage::query()->whereKey($message->id)->whereIn('status', [SmsMessage::QUEUED, SmsMessage::FAILED])
                ->update(['status' => SmsMessage::LOGGED, 'error' => 'Test mode: not sent to the customer.', 'sent_at' => null, 'updated_at' => now()]);

            return;
        }

        // Staff alerts are not held by the pause or the daily limit: they may be about why texts are held.
        if ($message->kind !== 'system_alert' && ($reason = SendingControls::holdReason()) !== null) {
            SmsMessage::query()->whereKey($message->id)->whereIn('status', [SmsMessage::QUEUED, SmsMessage::FAILED])
                ->update(['status' => SmsMessage::PAUSED, 'error' => $reason, 'updated_at' => now()]);

            return;
        }

        $claimed = SmsMessage::query()->whereKey($message->id)->whereIn('status', [SmsMessage::QUEUED, SmsMessage::FAILED])
            ->update(['status' => SmsMessage::SENDING, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return; // Already sent, being sent, or no longer meant to be sent.
        }
        // The claim was a query-builder UPDATE; reload so later updates compare against SENDING and are
        // always written (an Eloquent update skips a status equal to the stale in-memory one).
        $message->refresh();

        $result = $gateway->send($message->phone, $message->body);
        $attempts = $message->attempts + 1;

        if ($result['status'] === 'RETRY') {
            $lastTry = $this->attempts() >= $this->tries;
            $message->update([
                'status' => $lastTry ? SmsMessage::FAILED : SmsMessage::QUEUED,
                'error' => ($result['error'] ?? 'Temporary problem.').($lastTry ? '' : ' Trying again shortly.'),
                'attempts' => $attempts,
            ]);
            if (! $lastTry) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }

            return;
        }

        $message->update([
            'status' => $result['status'],
            'provider_message_id' => $result['provider_message_id'] ?? null,
            'error' => $result['error'] ?? null,
            'attempts' => $attempts,
            // When it was handed over: also for UNCONFIRMED, which may have gone out and counts toward the daily limit.
            'sent_at' => in_array($result['status'], [SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::LOGGED], true) ? now() : null,
        ]);
    }
}

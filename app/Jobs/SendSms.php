<?php

namespace App\Jobs;

use App\Http\Controllers\SmsDeliveryReportController;
use App\Models\SmsMessage;
use App\Sms\Messenger;
use App\Sms\SendingControls;
use App\Sms\SmsGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
            SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::QUEUED)
                ->update(['status' => SmsMessage::LOGGED, 'error' => 'Test mode: not sent to the customer.', 'sent_at' => null, 'updated_at' => now()]);

            return;
        }

        // Still right to send, as things are now (STOP, deactivated, new phone, paid, too old).
        if ($message->status === SmsMessage::QUEUED && ! app(Messenger::class)->checkBeforeSend($message)) {
            return;
        }
        // Test mode again on the phone as it is now: a customer's number corrected while the text waited took it
        // past test mode to the customer.
        // (Always: checkBeforeSend refreshes the message, so comparing with it never saw the change.)
        $phone = (string) SmsMessage::query()->whereKey($message->id)->value('phone');
        if (SendingControls::blockedByTestMode($phone, $message->kind)) {
            SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::QUEUED)
                ->update(['status' => SmsMessage::LOGGED, 'error' => 'Test mode: not sent to the customer.', 'sent_at' => null, 'updated_at' => now()]);

            return;
        }

        // The limit check and the claim together, one sender at a time: checked apart, two texts both saw room
        // for one more under the daily limit. Staff alerts are not held by the pause or the limit: they may be
        // about why texts are held. Only a QUEUED text is claimed: FAILED is the provider's word on an attempt
        // (a failed-delivery report), and a second copy of this job used to claim it and text the customer
        // again. A deliberate retry (Messenger::retry) puts it back to QUEUED first.
        $claimed = DB::transaction(function () use ($message): int {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-sms-claim'))");
            if ($message->kind !== 'system_alert' && ($reason = SendingControls::holdReason()) !== null) {
                SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::QUEUED)
                    ->update(['status' => SmsMessage::PAUSED, 'error' => $reason, 'updated_at' => now()]);

                return 0;
            }

            return SmsMessage::query()->whereKey($message->id)->where('status', SmsMessage::QUEUED)
                ->update(['status' => SmsMessage::SENDING, 'updated_at' => now()]);
        });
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
            // (A failed re-send keeps the time an earlier send was handed over: wiped, a warning that may have reached
            // the customer stopped counting and they were warned again the next morning.)
            'sent_at' => in_array($result['status'], [SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::LOGGED], true) ? now() : $message->sent_at,
        ]);
        // Gone to the first phone (or may have): the same text to the customer's second phone too.
        if (in_array($result['status'], [SmsMessage::SENT, SmsMessage::UNCONFIRMED], true)) {
            app(Messenger::class)->queueSecondPhone($message);
        }
        // A delivery report that beat the send's reply here.
        if (filled($result['provider_message_id'] ?? null) && ($early = Cache::pull(SmsDeliveryReportController::EARLY.$result['provider_message_id'])) !== null) {
            SmsDeliveryReportController::apply($message->refresh(), (string) $early['status'], (string) $early['reason']);
        }
    }
}

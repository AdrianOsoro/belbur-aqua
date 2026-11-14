<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Africa's Talking delivery reports: whether each text reached the phone. Secured by the same secret
 * as incoming texts (SMS_INBOUND_TOKEN); set the delivery-reports callback to /sms/delivery/<token>.
 */
class SmsDeliveryReportController extends Controller
{
    /** Africa's Talking statuses that are final; the rest (Sent, Submitted, Buffered) are still on the way. */
    private const FAILED = ['Failed', 'Rejected', 'AbsentSubscriber'];

    public function __invoke(Request $request, string $token): Response
    {
        $expected = (string) config('sms.inbound_token');
        abort_if(strlen($expected) < 32 || ! hash_equals($expected, $token), 404);

        $id = (string) $request->input('id', '');
        $status = (string) $request->input('status', '');
        $reason = (string) $request->input('failureReason', $status);
        $message = $id === '' ? null : SmsMessage::query()->where('provider_message_id', $id)->first();
        // A report can arrive before the send's own reply is saved (the provider id is not stored yet): kept
        // for an hour and applied when it is (SendSms). It used to be dropped, and the text stayed "Sent".
        if ($message === null && $id !== '' && ($status === 'Success' || in_array($status, self::FAILED, true))) {
            // A later "Failed" never replaces an earlier "Success" (reports can arrive out of order).
            if (($cached = Cache::get(self::EARLY.$id)) === null || ($cached['status'] ?? null) !== 'Success') {
                Cache::put(self::EARLY.$id, ['status' => $status, 'reason' => $reason], now()->addHour());
            }
        }
        if ($message !== null) {
            self::apply($message, $status, $reason);
        }

        return response('', 200);
    }

    public const EARLY = 'sms-early-delivery-report:';

    /** Record a delivery report on its message (never overriding a delivered or skipped one). */
    public static function apply(SmsMessage $message, string $status, string $reason): void
    {
        if (in_array($message->status, [SmsMessage::DELIVERED, SmsMessage::SKIPPED], true)) {
            return;
        }
        if ($status === 'Success') {
            $message->update(['status' => SmsMessage::DELIVERED, 'delivered_at' => now(), 'error' => null]);
        } elseif (in_array($status, self::FAILED, true)) {
            // The provider's own code kept too: the retry rules look for permanent ones (blacklist, invalid number).
            $message->update(['status' => SmsMessage::FAILED, 'error' => 'Not delivered: '.self::explain($reason).($reason !== self::explain($reason) ? ' ('.$reason.')' : '')]);
        }
    }

    /** Africa's Talking failure reasons in plain words. */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            'AbsentSubscriber' => 'the phone was off or out of coverage',
            'UserInBlacklist', 'UserInBlackList' => 'the customer has blocked promotional texts (needs a transactional sender ID)',
            'DeliveryFailure', 'SystemFailure', 'SystemError' => 'the network could not deliver it',
            'InvalidSenderId' => 'the sender ID is not set up on Africa\'s Talking (check the sender ID in settings)',
            'NotNetworkSubscriber', 'NotNetworkSubcriber' => 'the number is not on a network Africa\'s Talking reaches',
            'UserIsInactive', 'UserDoesNotExist' => 'the phone number is not in use',
            'DoNotDisturbRejection' => 'the customer has turned on Do Not Disturb for texts',
            'InsufficientBalance', 'InsufficientCredit' => 'not enough SMS credit',
            'InvalidPhoneNumber', 'UnsupportedNumberType' => 'the phone number is not valid',
            'UserAccountSuspended' => 'the phone line is suspended',
            'CouldNotRoute' => 'the network cannot route texts to this number',
            'RejectedByGateway' => 'the phone network refused texts to this number',
            default => $reason,
        };
    }
}

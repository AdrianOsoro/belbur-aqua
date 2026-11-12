<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Africa's Talking delivery reports: whether each text reached the phone. Secured by the same secret
 * as incoming texts (SMS_INBOUND_TOKEN); set the delivery-reports callback to /sms/delivery/<token>.
 */
class SmsDeliveryReportController extends Controller
{
    /** Africa's Talking statuses that are final; the rest (Sent, Submitted, Buffered) are still on the way. */
    private const FAILED = ['Failed', 'Rejected'];

    public function __invoke(Request $request, string $token): Response
    {
        $expected = (string) config('sms.inbound_token');
        abort_if(strlen($expected) < 32 || ! hash_equals($expected, $token), 404);

        $id = (string) $request->input('id', '');
        $status = (string) $request->input('status', '');
        $message = $id === '' ? null : SmsMessage::query()->where('provider_message_id', $id)->first();
        if ($message === null || in_array($message->status, [SmsMessage::DELIVERED, SmsMessage::SKIPPED], true)) {
            return response('', 200);
        }

        if ($status === 'Success') {
            $message->update(['status' => SmsMessage::DELIVERED, 'delivered_at' => now(), 'error' => null]);
        } elseif (in_array($status, self::FAILED, true)) {
            $reason = (string) $request->input('failureReason', $status);
            $message->update(['status' => SmsMessage::FAILED, 'error' => 'Not delivered: '.self::explain($reason)]);
        }

        return response('', 200);
    }

    /** Africa's Talking failure reasons in plain words. */
    private static function explain(string $reason): string
    {
        return match ($reason) {
            'AbsentSubscriber' => 'the phone was off or out of coverage',
            'UserInBlacklist', 'UserInBlackList' => 'the customer has blocked promotional texts (needs a transactional sender ID)',
            'DeliveryFailure', 'SystemFailure' => 'the network could not deliver it',
            'InsufficientBalance', 'InsufficientCredit' => 'not enough SMS credit',
            'InvalidPhoneNumber', 'UnsupportedNumberType' => 'the phone number is not valid',
            'UserAccountSuspended' => 'the phone line is suspended',
            default => $reason,
        };
    }
}

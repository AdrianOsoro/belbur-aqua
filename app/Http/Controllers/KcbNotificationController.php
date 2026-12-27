<?php

namespace App\Http\Controllers;

use App\Kcb\KcbNotification;
use App\Kcb\KcbSignature;
use App\Mpesa\MpesaPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * KCB's payment notifications (Buni IPN), for payments to its till and to the account: one URL takes both. Off unless
 * KCB_IPN_ENABLED. The URL carries a secret, and nothing is read before KCB's signature over it has been checked.
 */
class KcbNotificationController extends Controller
{
    /** Far more than any notification: a longer body is not one. */
    private const MAX_BYTES = 65536;

    public function __invoke(Request $request, string $token, MpesaPayments $payments): JsonResponse
    {
        $expected = (string) config('kcb.callback_token');
        abort_unless(config('kcb.enabled') && strlen($expected) >= 32 && hash_equals($expected, $token), 404);
        $allowed = (array) config('kcb.allowed_ips', []);
        // The connecting address itself, not a forwarded header a caller could fake.
        abort_if($allowed !== [] && ! in_array($request->server->getString('REMOTE_ADDR'), $allowed, true), 403);

        $key = KcbSignature::key();
        if ($key === null) {
            // Not refused for good: KCB may send it again once the key is right. (System health says so too.)
            Log::warning('KCB notification not taken: KCB_PUBLIC_KEY is missing or not a valid key.');

            return response()->json(['statusCode' => '1', 'statusMessage' => 'Not ready'], 503);
        }
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BYTES || ! KcbSignature::valid($key, $body, $request->headers->get('Signature'))) {
            Log::warning('KCB notification refused: its signature is missing or does not match.', ['bytes' => strlen($body), 'signed' => $request->headers->has('Signature')]);

            return response()->json(['statusCode' => '1', 'statusMessage' => 'Signature not valid'], 401);
        }
        $payload = json_decode($body, true);
        $payload = is_array($payload) ? $payload : [];
        try {
            $transaction = $payments->receiveKcbNotification(KcbNotification::read($payload));
        } catch (ValidationException $exception) {
            // Never the payload: it holds the payer's phone number and name.
            // Reported, not only logged: it is genuinely KCB's, so a customer's payment may be missing (System health).
            report(new RuntimeException('KCB sent a payment notification this app could not read: '.implode(', ', array_keys($exception->errors())).'. Check KCB\'s statement for a payment not on the M-Pesa page.'));

            return response()->json(KcbNotification::answer($payload, '', '1', 'Not a valid payment notification'), 422);
        }

        return response()->json(KcbNotification::answer($payload, (string) $transaction->id));
    }
}

<?php

namespace App\Http\Controllers;

use App\Mpesa\MpesaPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Safaricom's calls for the Paybill (Daraja C2B). Off unless MPESA_C2B_ENABLED; each URL carries a
 * secret token, and an IP allowlist can be added. Safaricom expects {"ResultCode": 0} to accept.
 */
class MpesaCallbackController extends Controller
{
    /** Before the payment completes: accept it. Unknown account numbers still go to review, not rejection. */
    public function validation(Request $request, string $token): JsonResponse
    {
        $this->authorizeCall($request, $token);

        return response()->json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }

    public function confirmation(Request $request, string $token, MpesaPayments $payments): JsonResponse
    {
        $this->authorizeCall($request, $token);
        try {
            $payments->receiveNotification($request->all());
        } catch (ValidationException $exception) {
            // Never the payload: it holds the payer's phone number and name. Only bounded identifiers to find it by.
            $short = fn (mixed $value): ?string => is_scalar($value) ? mb_substr((string) $value, 0, 64) : null;
            Log::warning('Rejected M-Pesa notification.', [
                'trans_id' => $short($request->input('TransID')), 'bill_ref' => $short($request->input('BillRefNumber')),
                'errors' => array_keys($exception->errors()),
            ]);

            return response()->json(['ResultCode' => 'C2B00016', 'ResultDesc' => 'Rejected'], 422);
        }

        return response()->json(['ResultCode' => '0', 'ResultDesc' => 'Accepted']);
    }

    private function authorizeCall(Request $request, string $token): void
    {
        $expected = (string) config('mpesa.c2b.callback_token');
        abort_unless(config('mpesa.c2b.enabled') && strlen($expected) >= 32 && hash_equals($expected, $token), 404);
        $allowed = config('mpesa.c2b.allowed_ips', []);
        // The connecting address itself, not a forwarded header a caller could fake.
        abort_if($allowed !== [] && ! in_array($request->server->getString('REMOTE_ADDR'), $allowed, true), 403);
    }
}

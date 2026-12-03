<?php

namespace App\Http\Controllers;

use App\Mpesa\PayPrompts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Safaricom's result for an M-Pesa prompt (Daraja M-Pesa Express callback). Public, no session or cookies; the
 * URL carries the same secret token as the C2B callbacks, and an address list can be added
 * (MPESA_STK_ALLOWED_IPS). Only results for prompts this app sent are taken, each once. Safaricom expects
 * {"ResultCode": 0} to stop retrying.
 */
class MpesaPromptCallbackController extends Controller
{
    public function __invoke(Request $request, string $token, PayPrompts $prompts): JsonResponse
    {
        $expected = (string) config('mpesa.c2b.callback_token');
        abort_unless(PayPrompts::available() && hash_equals($expected, $token), 404);
        $allowed = config('mpesa.stk.allowed_ips', []);
        // The connecting address itself, not a forwarded header a caller could fake.
        abort_if($allowed !== [] && ! in_array($request->server->getString('REMOTE_ADDR'), $allowed, true), 403);
        try {
            $prompts->receive($request->all(), $allowed !== []);
        } catch (NotFoundHttpException) {
            Log::warning('M-Pesa prompt result for a request this app did not send.', ['checkout' => $request->input('Body.stkCallback.CheckoutRequestID')]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Unknown request'], 404);
        } catch (ValidationException) {
            Log::warning('Rejected M-Pesa prompt result.', ['payload' => $request->all()]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 422);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}

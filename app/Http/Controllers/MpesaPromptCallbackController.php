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
 * URL carries its own secret token (MPESA_STK_CALLBACK_TOKEN, not the C2B one), and an address list can be added
 * (MPESA_STK_ALLOWED_IPS). Only results for prompts this app sent are taken, each once. Safaricom expects
 * {"ResultCode": 0} to stop retrying.
 */
class MpesaPromptCallbackController extends Controller
{
    public function __invoke(Request $request, string $token, PayPrompts $prompts): JsonResponse
    {
        $expected = (string) config('mpesa.stk.callback_token');
        abort_unless(PayPrompts::available() && hash_equals($expected, $token), 404);
        $allowed = config('mpesa.stk.allowed_ips', []);
        // The connecting address itself, not a forwarded header a caller could fake.
        abort_if($allowed !== [] && ! in_array($request->server->getString('REMOTE_ADDR'), $allowed, true), 403);
        try {
            $prompts->receive($request->all(), $allowed !== []);
        } catch (NotFoundHttpException) {
            Log::warning('M-Pesa prompt result for a request this app did not send.', self::logContext($request));

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Unknown request'], 404);
        } catch (ValidationException $exception) {
            Log::warning('Rejected M-Pesa prompt result.', self::logContext($request) + ['errors' => array_keys($exception->errors())]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 422);
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    /**
     * What is logged about a refused result: never the payload (the payer's phone number) and nothing unbounded
     * from the caller, who may be anyone holding the URL.
     *
     * @return array{checkout: string|null, result_code: string|null}
     */
    private static function logContext(Request $request): array
    {
        $short = fn (mixed $value, int $length): ?string => is_scalar($value) ? mb_substr((string) $value, 0, $length) : null;

        return [
            'checkout' => $short($request->input('Body.stkCallback.CheckoutRequestID'), 64),
            'result_code' => $short($request->input('Body.stkCallback.ResultCode'), 20),
        ];
    }
}

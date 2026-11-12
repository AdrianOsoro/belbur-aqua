<?php

namespace App\Http\Controllers;

use App\Sms\SelfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Text messages customers send to Belbur's number (Africa's Talking "incoming messages" callback).
 * Off unless SMS_INBOUND_TOKEN is set; the URL carries that secret.
 */
class InboundSmsController extends Controller
{
    public function __invoke(Request $request, string $token, SelfService $selfService): Response
    {
        $expected = (string) config('sms.inbound_token');
        abort_if(strlen($expected) < 32 || ! hash_equals($expected, $token), 404);
        $selfService->handle((string) $request->input('from', ''), (string) $request->input('text', ''));

        return response('', 200);
    }
}

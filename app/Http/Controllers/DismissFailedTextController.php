<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use App\Sms\Messenger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Takes a failed text off the Overview's Today list, for every administrator. It stays on Messages as it was. */
class DismissFailedTextController extends Controller
{
    public function __invoke(Request $request, SmsMessage $message, Messenger $messenger): RedirectResponse
    {
        $dismissed = $messenger->dismissFromOverview($message, $request->user());

        return redirect()->route('dashboard')->with('today', [
            'open' => 'sms-failed',
            'message' => $dismissed ? 'Dismissed. The text is still on Messages.' : 'That text was already dismissed or sent again.',
        ]);
    }
}

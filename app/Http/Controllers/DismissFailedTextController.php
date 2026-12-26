<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use App\Support\ActivityLog;
use App\Support\Staff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Takes a failed text off the Overview's Today list, for every administrator. It stays on Messages as it was. */
class DismissFailedTextController extends Controller
{
    public function __invoke(Request $request, SmsMessage $message): RedirectResponse
    {
        $dismissed = DB::transaction(function () use ($request, $message): bool {
            $user = Staff::admin($request->user());
            // (Not through the model, which would set updated_at: a failure counts as recent by it, so dismissing one
            // would have put it back among those "Try failed texts again" sends.)
            $updated = DB::table('sms_messages')->where('id', $message->id)->where('status', SmsMessage::FAILED)
                ->where(fn ($q) => $q->whereNull('overview_dismissed_at')->orWhereColumn('overview_dismissed_at', '<', 'updated_at'))
                ->update(['overview_dismissed_at' => now(), 'overview_dismissed_by' => $user->id]);
            if ($updated === 1) {
                ActivityLog::record('dismissed', $message, [], 'Failed text to '.($message->customer->name ?? $message->phone ?? 'staff').' taken off the Overview: '.$message->error);
            }

            return $updated === 1;
        });

        return redirect()->route('dashboard')->with('today', [
            'open' => 'sms-failed',
            'message' => $dismissed ? 'Dismissed. The text is still on Messages.' : 'That text was already dismissed or sent again.',
        ]);
    }
}

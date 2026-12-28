<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Signs a staff member out everywhere: a new password, or an account switched off, ends every sign-in. */
final class StaffSessions
{
    public static function end(User $user): void
    {
        // Database sessions (the production driver) are ended at once; other drivers expire them, and the
        // per-request active check still refuses a deactivated account.
        $table = (string) config('session.table', 'sessions');
        if (Schema::hasTable($table)) {
            DB::table($table)->where('user_id', $user->id)->delete();
        }
        $user->forceFill(['remember_token' => null])->saveQuietly();
    }
}

<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The single staff-authorization rule for domain writers.
 *
 * Administrators perform every operation. Meter agents may only record meter readings.
 * The acting user is reloaded and share-locked so a role or active-flag change cannot race a
 * write; FOR SHARE does not conflict with the KEY SHARE locks taken by creator foreign keys.
 */
final class Staff
{
    public static function admin(?User $user): User
    {
        return self::fresh($user, ['ADMIN'], 'Only active administrators can perform this action.');
    }

    public static function readingRecorder(?User $user): User
    {
        return self::fresh($user, ['ADMIN', 'METER_AGENT'], 'Only active administrators and meter agents can record meter readings.');
    }

    /** @param list<string> $roles */
    private static function fresh(?User $user, array $roles, string $message): User
    {
        $fresh = $user === null ? null : User::query()->whereKey($user->id)->sharedLock()->first();
        if (! $fresh instanceof User || ! $fresh->active || ! in_array($fresh->role, $roles, true)) {
            throw new AuthorizationException($message);
        }

        return $fresh;
    }
}

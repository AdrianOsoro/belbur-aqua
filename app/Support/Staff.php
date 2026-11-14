<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * The single definition of who may do what.
 *
 * Administrators perform every operation; meter agents may only record meter readings. Each
 * ability lists the roles allowed it: these back the Laravel Gates (`@can`, `Gate::allows`), the
 * `ability:` route middleware, and the checks inside every domain writer. Adding a role (for
 * example a cashier) means adding it here.
 *
 * Writers reload and share-lock the acting user so a role or active-flag change cannot race a
 * write; FOR SHARE does not conflict with the KEY SHARE locks taken by creator foreign keys.
 */
final class Staff
{
    public const ADMIN = 'ADMIN';

    public const METER_AGENT = 'METER_AGENT';

    /** @var array<string, list<string>> ability => roles allowed */
    public const ABILITIES = [
        'manage' => [self::ADMIN],
        'record-readings' => [self::ADMIN, self::METER_AGENT],
    ];

    /**
     * The account automatic work is recorded as (M-Pesa payments, reconnections the system runs). Created on
     * first use: it cannot be signed in to (random password, undeliverable address).
     */
    public static function automatic(): User
    {
        $user = User::query()->firstOrCreate(['email' => config('mpesa.c2b.system_user_email')], [
            'name' => 'Automatic (system)', 'role' => self::ADMIN, 'active' => true, 'password' => Str::random(64),
        ]);
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->saveQuietly();
        }

        return $user;
    }

    /** Whether this (already loaded) user may use an ability. Inactive users may do nothing. */
    public static function permits(?User $user, string $ability): bool
    {
        return $user !== null && $user->active && in_array($user->role, self::ABILITIES[$ability] ?? [], true);
    }

    public static function admin(?User $user): User
    {
        return self::fresh($user, 'manage', 'Only active administrators can perform this action.');
    }

    public static function readingRecorder(?User $user): User
    {
        return self::fresh($user, 'record-readings', 'Only active administrators and meter agents can record meter readings.');
    }

    private static function fresh(?User $user, string $ability, string $message): User
    {
        $fresh = $user === null ? null : User::query()->whereKey($user->id)->sharedLock()->first();
        if (! $fresh instanceof User || ! self::permits($fresh, $ability)) {
            throw new AuthorizationException($message);
        }

        return $fresh;
    }
}

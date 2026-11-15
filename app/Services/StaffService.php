<?php

namespace App\Services;

use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Staff accounts: administrators add, change, deactivate and reset passwords for other staff.
 * There is always at least one active administrator, and nobody can demote or deactivate themselves.
 */
class StaffService
{
    public const ROLES = [Staff::ADMIN => 'Administrator', Staff::METER_AGENT => 'Meter agent'];

    /** An administrator vouches for the address, so the account is verified and can sign in at once. */
    public function create(User $actor, string $name, string $email, string $role, string $password): User
    {
        $this->assertRole($role);

        return DB::transaction(function () use ($actor, $name, $email, $role, $password) {
            Staff::admin($actor);
            $user = User::query()->create([
                'name' => trim($name), 'email' => mb_strtolower(trim($email)), 'role' => $role,
                'active' => true, 'password' => $password,
            ]);
            $user->forceFill(['email_verified_at' => now()])->saveQuietly();

            return $user;
        });
    }

    public function update(User $actor, User $user, string $name, string $email, string $role): User
    {
        $this->assertRole($role);

        return DB::transaction(function () use ($actor, $user, $name, $email, $role) {
            // Every administrator row first, in one order, then the actor's own check: checking the actor first
            // (a share lock) and then locking all administrators let two administrators deadlock (review item 16).
            $user = $this->lockedAdmins($user);
            $actor = Staff::admin($actor);
            $this->assertNotSystem($user);
            if ($user->is($actor) && $role !== Staff::ADMIN) {
                throw ValidationException::withMessages(['role' => 'You cannot remove your own administrator role. Ask another administrator.']);
            }
            if ($user->role === Staff::ADMIN && $role !== Staff::ADMIN) {
                $this->assertAnotherActiveAdmin($user);
            }
            $email = mb_strtolower(trim($email));
            if ($email !== $user->email) {
                // A changed address is vouched for by the administrator, like a new account.
                $user->forceFill(['email_verified_at' => now()]);
            }
            $user->fill(['name' => trim($name), 'email' => $email, 'role' => $role])->save();

            return $user;
        });
    }

    public function setActive(User $actor, User $user, bool $active): User
    {
        return DB::transaction(function () use ($actor, $user, $active) {
            $user = $this->lockedAdmins($user); // first: see update()
            $actor = Staff::admin($actor);
            $this->assertNotSystem($user);
            if (! $active) {
                if ($user->is($actor)) {
                    throw ValidationException::withMessages(['active' => 'You cannot deactivate your own account.']);
                }
                if ($user->role === Staff::ADMIN) {
                    $this->assertAnotherActiveAdmin($user);
                }
            }
            $user->update(['active' => $active]);
            if (! $active) {
                $this->endSessions($user);
            }

            return $user;
        });
    }

    /** Set a temporary password the person should change after signing in; their other sessions end. */
    public function resetPassword(User $actor, User $user, string $password): void
    {
        DB::transaction(function () use ($actor, $user, $password) {
            // (Two administrators resetting each other's passwords deadlocked the same way: see update().)
            $user = $this->lockedAdmins($user);
            Staff::admin($actor);
            $this->assertNotSystem($user);
            $user->update(['password' => $password]);
            $this->endSessions($user);
            ActivityLog::record('password_reset', $user, description: 'Password reset by an administrator');
        });
    }

    /** Lock every administrator row (fixed order) so concurrent changes cannot leave none active. */
    private function lockedAdmins(User $user): User
    {
        User::query()->where('role', Staff::ADMIN)->orderBy('id')->lockForUpdate()->get();

        return User::query()->lockForUpdate()->findOrFail($user->id);
    }

    private function assertAnotherActiveAdmin(User $user): void
    {
        // The automatic account is not a person who can administer anything.
        $others = User::query()->where('role', Staff::ADMIN)->where('active', true)->where('is_system', false)->whereKeyNot($user->id)->exists();
        if (! $others) {
            throw ValidationException::withMessages(['role' => 'This is the only active administrator. Make someone else an administrator first.']);
        }
    }

    /** The automatic account (Staff::automatic) is the system's own: nobody edits, deactivates or signs in as it. */
    private function assertNotSystem(User $user): void
    {
        if ($user->is_system) {
            throw ValidationException::withMessages(['email' => 'The automatic account is managed by the system and cannot be changed.']);
        }
    }

    private function assertRole(string $role): void
    {
        if (! array_key_exists($role, self::ROLES)) {
            throw ValidationException::withMessages(['role' => 'Choose a valid role.']);
        }
    }

    private function endSessions(User $user): void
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

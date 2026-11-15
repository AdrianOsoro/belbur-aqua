<?php

namespace App\Providers;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class ActiveUserProvider extends EloquentUserProvider
{
    /** @param array<string, mixed> $credentials */
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        return parent::validateCredentials($user, $credentials)
            && $user instanceof Model
            && (bool) $user->getAttribute('active');
    }

    /**
     * Sign-in and password-reset lookups never find the automatic account (Staff::automatic): nobody signs in as it.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $user = parent::retrieveByCredentials($credentials);

        return $user instanceof Model && $user->getAttribute('is_system') ? null : $user;
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        $user = parent::retrieveByToken($identifier, $token);

        return $user?->getAttribute('active') ? $user : null;
    }
}

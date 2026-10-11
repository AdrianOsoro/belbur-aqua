<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('BELBUR_ADMIN_EMAIL');
        $name = env('BELBUR_ADMIN_NAME', 'Belbur Administrator');
        $password = env('BELBUR_ADMIN_PASSWORD');

        $validator = Validator::make(
            compact('email', 'name', 'password'),
            [
                'email' => ['required', 'string', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:12'],
            ]
        );

        if ($validator->fails()) {
            throw new RuntimeException(
                'AdminUserSeeder requires a valid BELBUR_ADMIN_EMAIL, a non-empty BELBUR_ADMIN_NAME '
                .'(or its default), and a BELBUR_ADMIN_PASSWORD of at least 12 characters.'
            );
        }

        // Bcrypt must not silently truncate credentials beyond its 72-byte limit.
        if (config('hashing.driver', 'bcrypt') === 'bcrypt' && strlen($password) > 72) {
            throw new RuntimeException('BELBUR_ADMIN_PASSWORD must not exceed 72 bytes when using bcrypt.');
        }

        // Seeding is not an account-management or password-reset operation.
        User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'role' => 'ADMIN',
                'active' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}

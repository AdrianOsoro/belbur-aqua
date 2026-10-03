<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => env('BELBUR_ADMIN_EMAIL')],
            [
                'name' => env('BELBUR_ADMIN_NAME', 'Belbur Administrator'),
                'password' => Hash::make(env('BELBUR_ADMIN_PASSWORD')),
                'role' => 'ADMIN',
                'active' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}

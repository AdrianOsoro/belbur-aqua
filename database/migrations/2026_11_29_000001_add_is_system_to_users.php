<?php

use App\Support\Staff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The automatic account is found by this flag, not by its email address: a member of staff who gave themselves
 * that address must not become the account automatic work runs as. At most one such account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_system')->default(false);
        });
        DB::statement('CREATE UNIQUE INDEX users_single_system_account ON users (is_system) WHERE is_system');
        // The account created before this flag: the configured address, with the name and role it was created with.
        DB::table('users')->where('email', config('mpesa.c2b.system_user_email'))
            ->where('name', 'Automatic (system)')->where('role', Staff::ADMIN)->limit(1)->update(['is_system' => true]);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_single_system_account');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_system');
        });
    }
};

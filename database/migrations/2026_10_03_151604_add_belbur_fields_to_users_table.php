<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 30)
                ->default('METER_AGENT');
    
            $table->boolean('active')
                ->default(true);
    
            $table->timestampTz('last_login_at')
                ->nullable();
        });
    
        DB::statement("
            ALTER TABLE users
            ADD CONSTRAINT users_role_check
            CHECK (role IN ('ADMIN', 'METER_AGENT'))
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("
            ALTER TABLE users
            DROP CONSTRAINT IF EXISTS users_role_check
        ");
    
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'role',
                'active',
                'last_login_at',
            ]);
        });
    }
};

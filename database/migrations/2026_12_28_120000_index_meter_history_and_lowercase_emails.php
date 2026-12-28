<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A meter's or a connection's whole history, removed meters included: the only indexes were for the one in use,
     * so each look-up read the table. And staff emails in small letters, as sign-in looks them up (left alone where
     * that would match another account).
     */
    public function up(): void
    {
        Schema::table('meter_installations', function (Blueprint $table) {
            $table->index('connection_id');
            $table->index('meter_id');
        });
        DB::statement('UPDATE users SET email = LOWER(TRIM(email)) WHERE email <> LOWER(TRIM(email))
            AND NOT EXISTS (SELECT 1 FROM users o WHERE o.id <> users.id AND LOWER(TRIM(o.email)) = LOWER(TRIM(users.email)))');
    }

    public function down(): void
    {
        Schema::table('meter_installations', function (Blueprint $table) {
            $table->dropIndex(['connection_id']);
            $table->dropIndex(['meter_id']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The eye button in the admin header: whether money amounts are hidden on screen ("KES ••••••"), like the hidden
 * balance in the M-Pesa app. Hidden by default (the administrators asked for an overview that does not show money
 * to whoever is standing nearby). Kept per person, so it follows them to another device.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('hide_amounts')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('hide_amounts');
        });
    }
};

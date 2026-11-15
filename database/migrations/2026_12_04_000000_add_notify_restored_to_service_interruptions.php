<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether staff chose to text customers that supply is back (set when the interruption ends), so a "restored"
 * notice whose job was lost can be queued again (sms:recover). Null until it ends, and for older ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_interruptions', function (Blueprint $table) {
            $table->boolean('notify_restored')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('service_interruptions', function (Blueprint $table) {
            $table->dropColumn('notify_restored');
        });
    }
};

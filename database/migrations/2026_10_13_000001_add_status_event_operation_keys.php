<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connection_status_events', function (Blueprint $table) {
            $table->string('operation_key', 100)->nullable()->unique();
            $table->string('operation_payload_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('connection_status_events')->whereNotNull('operation_key')->exists()) {
            throw new RuntimeException('Cannot remove recorded disconnection operation keys. Use a safe forward migration instead.');
        }

        Schema::table('connection_status_events', function (Blueprint $table) {
            $table->dropUnique(['operation_key']);
            $table->dropColumn(['operation_key', 'operation_payload_hash']);
        });
    }
};

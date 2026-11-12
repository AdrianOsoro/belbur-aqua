<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Africa's Talking reports whether each text reached the phone: DELIVERED, or FAILED with a reason.
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable();
            $table->index('provider_message_id');
        });
        DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
        DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('HELD', 'QUEUED', 'SENT', 'DELIVERED', 'LOGGED', 'FAILED', 'SKIPPED'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE sms_messages SET status = 'SENT' WHERE status = 'DELIVERED'");
        DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
        DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('HELD', 'QUEUED', 'SENT', 'LOGGED', 'FAILED', 'SKIPPED'))");
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn('delivered_at');
        });
    }
};

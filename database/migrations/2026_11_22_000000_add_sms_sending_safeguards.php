<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SENDING: claimed by one queue worker, so no second worker or click can send it too.
        // UNCONFIRMED: Africa's Talking gave no clear answer; the text may have gone out, so it is never re-sent on its own.
        // PAUSED: held back by the pause switch or the daily limit until an administrator sends it.
        DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
        DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('HELD', 'QUEUED', 'SENDING', 'SENT', 'DELIVERED', 'UNCONFIRMED', 'LOGGED', 'FAILED', 'PAUSED', 'SKIPPED'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE sms_messages SET status = 'FAILED' WHERE status IN ('SENDING', 'UNCONFIRMED', 'PAUSED')");
        DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
        DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('HELD', 'QUEUED', 'SENT', 'DELIVERED', 'LOGGED', 'FAILED', 'SKIPPED'))");
    }
};

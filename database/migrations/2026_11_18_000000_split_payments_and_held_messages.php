<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One M-Pesa payment can pay for several customers (someone paying for more than one meter).
        // A payment sharing its reference with an earlier one is marked as a confirmed share.
        Schema::table('payments', function (Blueprint $table) {
            $table->boolean('reference_shared')->default(false);
        });

        // Bill texts can wait for an administrator to review them before sending.
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
            DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('HELD', 'QUEUED', 'SENT', 'LOGGED', 'FAILED', 'SKIPPED'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::table('sms_messages')->where('status', 'HELD')->update(['status' => 'SKIPPED']);
            DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT IF EXISTS sms_messages_status_check');
            DB::statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_status_check CHECK (status IN ('QUEUED', 'SENT', 'LOGGED', 'FAILED', 'SKIPPED'))");
        }
        Schema::table('sms_messages', fn (Blueprint $table) => $table->dropColumn('edited_at'));
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('reference_shared'));
    }
};

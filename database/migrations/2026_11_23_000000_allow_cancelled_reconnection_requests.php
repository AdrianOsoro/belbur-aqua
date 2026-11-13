<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A reconnection request is CANCELLED when its connection is closed for good: it can never be
        // confirmed, and must not wait on the dashboard and the field list for ever.
        Schema::table('reconnection_requests', fn ($table) => $table->timestamp('cancelled_at')->nullable());
        DB::statement('ALTER TABLE reconnection_requests DROP CONSTRAINT IF EXISTS reconnection_requests_status_check');
        DB::statement("ALTER TABLE reconnection_requests ADD CONSTRAINT reconnection_requests_status_check CHECK (status IN ('PENDING', 'APPROVED', 'CONFIRMED', 'CANCELLED'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE reconnection_requests SET status = 'PENDING' WHERE status = 'CANCELLED'");
        DB::statement('ALTER TABLE reconnection_requests DROP CONSTRAINT IF EXISTS reconnection_requests_status_check');
        DB::statement("ALTER TABLE reconnection_requests ADD CONSTRAINT reconnection_requests_status_check CHECK (status IN ('PENDING', 'APPROVED', 'CONFIRMED'))");
        Schema::table('reconnection_requests', fn ($table) => $table->dropColumn('cancelled_at'));
    }
};

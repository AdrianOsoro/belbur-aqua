<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->string('reading_purpose', 20)->default('BILLING');
            $table->dropUnique('meter_readings_installation_period_unique');
            $table->index(['meter_installation_id', 'reading_date', 'id'], 'meter_readings_daily_lookup');
        });

        DB::statement("ALTER TABLE meter_readings ADD CONSTRAINT meter_readings_purpose_check CHECK (reading_purpose IN ('BILLING', 'MONITORING'))");
        DB::statement("CREATE UNIQUE INDEX meter_readings_installation_billing_unique ON meter_readings (meter_installation_id, billing_period) WHERE reading_purpose = 'BILLING'");
    }

    public function down(): void
    {
        // Do not silently discard monitoring history to restore the old monthly-only constraint.
        if (DB::table('meter_readings')->select('meter_installation_id', 'billing_period')
            ->groupBy('meter_installation_id', 'billing_period')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot roll back while multiple readings exist for an installation and billing month.');
        }

        DB::statement('DROP INDEX meter_readings_installation_billing_unique');
        DB::statement('ALTER TABLE meter_readings DROP CONSTRAINT meter_readings_purpose_check');
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->dropIndex('meter_readings_daily_lookup');
            $table->dropColumn('reading_purpose');
            $table->unique(['meter_installation_id', 'billing_period'], 'meter_readings_installation_period_unique');
        });
    }
};

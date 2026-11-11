<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An estimated billing reading stands in for a meter that could not be read; the next actual
        // reading trues it up. estimate_basis says how it was worked out, for the admin and the bill.
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->boolean('is_estimated')->default(false);
            $table->string('estimate_basis')->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE meter_readings ADD CONSTRAINT meter_readings_estimate_is_billing CHECK (NOT is_estimated OR reading_purpose = 'BILLING')");
            DB::statement('CREATE INDEX meter_readings_estimated_idx ON meter_readings (meter_installation_id, billing_period) WHERE is_estimated');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS meter_readings_estimated_idx');
            DB::statement('ALTER TABLE meter_readings DROP CONSTRAINT IF EXISTS meter_readings_estimate_is_billing');
        }
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->dropColumn(['is_estimated', 'estimate_basis']);
        });
    }
};

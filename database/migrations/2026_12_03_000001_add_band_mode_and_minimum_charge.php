<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The billing engine, part 1 (owner's choice, 3 Dec 2026). A tariff charges its bands either WHOLE (all of
        // a month's water at the rate of the band it falls in, as every tariff did before) or STEPPED (each band
        // charges only its own part, as Kenyan tariffs commonly do), and may set a minimum charge a month. Fixed
        // when the tariff is created: a tariff is never edited, only superseded, so old bills keep their rules.
        Schema::table('tariff_schedules', function ($table) {
            $table->string('band_mode', 10)->default('WHOLE');
            $table->decimal('minimum_charge', 12, 2)->nullable();
        });
        DB::statement("ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_band_mode_check CHECK (band_mode IN ('WHOLE', 'STEPPED'))");
        DB::statement('ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_minimum_charge_check CHECK (minimum_charge IS NULL OR minimum_charge > 0)');

        // A stepped bill keeps each band's part ([{from, to, m3, rate, charge}], what the bill prints); a bill
        // topped up to the minimum keeps the top-up as its own line.
        Schema::table('bills', function ($table) {
            $table->jsonb('water_bands')->nullable();
            $table->decimal('minimum_top_up', 12, 2)->default(0);
        });
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_minimum_top_up_check CHECK (minimum_top_up >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bills DROP CONSTRAINT bills_minimum_top_up_check');
        Schema::table('bills', function ($table) {
            $table->dropColumn(['water_bands', 'minimum_top_up']);
        });
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_minimum_charge_check');
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_band_mode_check');
        Schema::table('tariff_schedules', function ($table) {
            $table->dropColumn(['band_mode', 'minimum_charge']);
        });
    }
};

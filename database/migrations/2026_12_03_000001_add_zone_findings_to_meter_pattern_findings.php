<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // meter-patterns 0.2: a meter that fell behind its zone, and guessed readings; every finding says how much
        // water it is about (m³ a month; none for guessed readings), so the data health page lists the most first.
        Schema::table('meter_pattern_findings', function ($table) {
            $table->decimal('water_at_stake', 10, 1)->nullable();
        });
        DB::statement('ALTER TABLE meter_pattern_findings DROP CONSTRAINT meter_pattern_findings_kind_check');
        DB::statement("ALTER TABLE meter_pattern_findings ADD CONSTRAINT meter_pattern_findings_kind_check CHECK (kind IN ('swapped_digits', 'sustained_drop', 'steady_climb', 'fell_behind_zone', 'guessed_readings'))");
        DB::statement('ALTER TABLE meter_pattern_findings ADD CONSTRAINT meter_pattern_findings_water_check CHECK (water_at_stake IS NULL OR water_at_stake >= 0)');
    }

    public function down(): void
    {
        DB::table('meter_pattern_findings')->whereIn('kind', ['fell_behind_zone', 'guessed_readings'])->delete();
        DB::statement('ALTER TABLE meter_pattern_findings DROP CONSTRAINT meter_pattern_findings_water_check');
        DB::statement('ALTER TABLE meter_pattern_findings DROP CONSTRAINT meter_pattern_findings_kind_check');
        DB::statement("ALTER TABLE meter_pattern_findings ADD CONSTRAINT meter_pattern_findings_kind_check CHECK (kind IN ('swapped_digits', 'sustained_drop', 'steady_climb'))");
        Schema::table('meter_pattern_findings', function ($table) {
            $table->dropColumn('water_at_stake');
        });
    }
};

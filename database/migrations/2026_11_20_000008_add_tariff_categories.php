<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each connection is charged on its category's tariff (a home and a shop of the same customer can
        // differ). Everything existing is Domestic, so current billing is unchanged.
        Schema::table('connections', function (Blueprint $table) {
            $table->string('tariff_category', 20)->default('DOMESTIC');
        });
        DB::statement("ALTER TABLE connections ADD CONSTRAINT connections_tariff_category_check CHECK (tariff_category IN ('DOMESTIC', 'COMMERCIAL', 'INSTITUTION', 'KIOSK'))");

        Schema::table('tariff_schedules', function (Blueprint $table) {
            $table->string('category', 20)->default('DOMESTIC');
        });
        DB::statement("ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_category_check CHECK (category IN ('DOMESTIC', 'COMMERCIAL', 'INSTITUTION', 'KIOSK'))");

        // Periods must not overlap within a category (btree_gist lets the exclusion compare the category).
        // btree_gist is a trusted extension: the database owner may enable it.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_period_non_overlap');
        DB::statement("ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_period_non_overlap EXCLUDE USING gist (category WITH =, daterange(effective_from, effective_to, '[]') WITH &&)");
        Schema::table('tariff_schedules', function (Blueprint $table) {
            $table->dropUnique(['effective_from']);
            $table->unique(['category', 'effective_from'], 'tariff_schedules_effective_from_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tariff_schedules', function (Blueprint $table) {
            $table->dropUnique('tariff_schedules_effective_from_unique');
            $table->unique('effective_from');
        });
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_period_non_overlap');
        DB::statement("ALTER TABLE tariff_schedules ADD CONSTRAINT tariff_schedules_period_non_overlap EXCLUDE USING gist (daterange(effective_from, effective_to, '[]') WITH &&)");
        DB::statement('ALTER TABLE tariff_schedules DROP CONSTRAINT tariff_schedules_category_check');
        Schema::table('tariff_schedules', fn (Blueprint $table) => $table->dropColumn('category'));
        DB::statement('ALTER TABLE connections DROP CONSTRAINT connections_tariff_category_check');
        Schema::table('connections', fn (Blueprint $table) => $table->dropColumn('tariff_category'));
    }
};

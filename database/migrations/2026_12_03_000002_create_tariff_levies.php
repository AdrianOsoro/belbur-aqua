<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The billing engine, part 2 (owner's choice, 3 Dec 2026): levies such as a sewerage or conservation levy,
        // each a percentage of a bill's water charge, shown as its own line. Part of the tariff, fixed when it is
        // created (tariffs are superseded, never edited), so old bills keep the levies they were made with.
        Schema::create('tariff_levies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tariff_schedule_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('percent', 7, 4);
            $table->unsignedSmallInteger('position');
            $table->timestamps();
            $table->unique(['tariff_schedule_id', 'position']);
        });
        DB::statement('ALTER TABLE tariff_levies ADD CONSTRAINT tariff_levies_percent_check CHECK (percent > 0 AND percent <= 100)');
        DB::statement('CREATE UNIQUE INDEX tariff_levies_name_unique ON tariff_levies (tariff_schedule_id, lower(name))');

        // A bill keeps the levies it charged ([{name, percent, amount}], what it prints) and their total.
        Schema::table('bills', function ($table) {
            $table->jsonb('levies')->nullable();
            $table->decimal('levies_total', 12, 2)->default(0);
        });
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_levies_total_check CHECK (levies_total >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bills DROP CONSTRAINT bills_levies_total_check');
        Schema::table('bills', function ($table) {
            $table->dropColumn(['levies', 'levies_total']);
        });
        Schema::dropIfExists('tariff_levies');
    }
};

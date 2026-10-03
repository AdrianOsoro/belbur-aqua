<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tariff_brackets', function (Blueprint $table) {
            $table->id();
        
            $table->foreignId('tariff_schedule_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->decimal('min_consumption', 12, 4);
            $table->decimal('max_consumption', 12, 4)->nullable();
        
            $table->decimal('rate_per_m3', 12, 2);
        
            $table->timestamps();
        });

        DB::statement("
            ALTER TABLE tariff_brackets
            ADD CONSTRAINT tariff_brackets_min_nonnegative
            CHECK (min_consumption >= 0)
        ");

        DB::statement("
            ALTER TABLE tariff_brackets
            ADD CONSTRAINT tariff_brackets_max_valid
                CHECK (
                    max_consumption IS NULL
                    OR max_consumption >= min_consumption
                )
        ");

        DB::statement("
            ALTER TABLE tariff_brackets
            ADD CONSTRAINT tariff_brackets_rate_nonnegative
            CHECK (rate_per_m3 >= 0)
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tariff_brackets');
    }
};

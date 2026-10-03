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
        Schema::create('tariff_schedules', function (Blueprint $table) {
            $table->id();
        
            $table->string('name', 100);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
        
            $table->decimal('standing_fee', 12, 2);
            $table->unsignedInteger('due_days');
        
            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();
        
            $table->timestamps();
        
            $table->unique('effective_from');
        });

        DB::statement("
            ALTER TABLE tariff_schedules
            ADD CONSTRAINT tariff_schedules_standing_fee_nonnegative
            CHECK (standing_fee >= 0)
        ");

        DB::statement("
            ALTER TABLE tariff_schedules
            ADD CONSTRAINT tariff_schedules_dates_valid
            CHECK (effective_to IS NULL OR effective_to >= effective_from)
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tariff_schedules');
    }
};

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
        Schema::create('meter_readings', function (Blueprint $table) {
            $table->id();
        
            $table->foreignId('meter_installation_id')
                ->constrained()
                ->restrictOnDelete();
        
            // First day of the billing month, e.g. 2026-10-01
            $table->date('billing_period');
        
            // Actual date the agent read the meter.
            $table->date('reading_date');
        
            $table->decimal('reading_value', 12, 4);
        
            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();
        
            $table->text('notes')->nullable();
        
            $table->timestamps();
        
            $table->unique(
                ['meter_installation_id', 'billing_period'],
                'meter_readings_installation_period_unique'
            );
        });

        DB::statement("
            ALTER TABLE meter_readings
            ADD CONSTRAINT meter_readings_value_nonnegative
            CHECK (reading_value >= 0)
        ");

        DB::statement("
            ALTER TABLE meter_readings
            ADD CONSTRAINT meter_readings_period_first_day
            CHECK (EXTRACT(DAY FROM billing_period) = 1)
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('meter_readings');
    }
};

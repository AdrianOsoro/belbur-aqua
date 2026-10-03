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
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
        
            $table->string('bill_number', 40)->unique();
        
            $table->foreignId('connection_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->foreignId('meter_reading_id')
                ->unique()
                ->constrained()
                ->restrictOnDelete();
        
            $table->foreignId('tariff_schedule_id')
                ->constrained()
                ->restrictOnDelete();
        
            $table->date('billing_period');
        
            $table->decimal('previous_reading', 12, 4);
            $table->decimal('current_reading', 12, 4);
            $table->decimal('consumption', 12, 4);
        
            $table->decimal('rate_per_m3', 12, 2);
            $table->decimal('consumption_charge', 12, 2);
            $table->decimal('standing_fee', 12, 2);
            $table->decimal('total_charges', 12, 2);
        
            $table->date('due_date');
        
            $table->string('status', 20)->default('UNPAID');
        
            $table->timestamps();
        
            $table->unique(
                ['connection_id', 'billing_period'],
                'bills_connection_period_unique'
            );
        });

        DB::statement("
            ALTER TABLE bills
            ADD CONSTRAINT bills_readings_valid
            CHECK (current_reading >= previous_reading)
        ");

        DB::statement("
            ALTER TABLE bills
            ADD CONSTRAINT bills_consumption_nonnegative
            CHECK (consumption >= 0)
        ");

        DB::statement("
            ALTER TABLE bills
            ADD CONSTRAINT bills_amounts_nonnegative
            CHECK (
                rate_per_m3 >= 0
                AND consumption_charge >= 0
                AND standing_fee >= 0
                AND total_charges >= 0
            )
        ");

        DB::statement("
            ALTER TABLE bills
            ADD CONSTRAINT bills_status_check
            CHECK (status IN ('UNPAID', 'PARTIALLY_PAID', 'PAID', 'VOID'))
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bills');
    }
};

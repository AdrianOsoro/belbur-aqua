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
        Schema::create(
            'account_adjustments',
            function (Blueprint $table) {
                $table->id();
    
                $table->foreignId('customer_id')
                    ->constrained()
                    ->restrictOnDelete();
    
                $table->foreignId('connection_id')
                    ->nullable()
                    ->constrained()
                    ->restrictOnDelete();
    
                $table->string('type');
    
                $table->decimal(
                    'amount',
                    12,
                    2
                );
    
                $table->date(
                    'adjustment_date'
                );
    
                $table->string('reference')
                    ->nullable();
    
                $table->text('reason');
    
                $table->foreignId('created_by')
                    ->constrained('users')
                    ->restrictOnDelete();
    
                $table->timestamps();
            }
        );
    
        DB::statement("
            ALTER TABLE account_adjustments
            ADD CONSTRAINT account_adjustments_type_check
            CHECK (
                type IN (
                    'OPENING_BALANCE',
                    'DEBIT_ADJUSTMENT',
                    'CREDIT_ADJUSTMENT'
                )
            )
        ");
    
        DB::statement("
            ALTER TABLE account_adjustments
            ADD CONSTRAINT account_adjustments_amount_check
            CHECK (amount > 0)
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(
            'account_adjustments'
        );
    }
};

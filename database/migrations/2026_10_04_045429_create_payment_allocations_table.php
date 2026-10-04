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
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
    
            $table->foreignId('payment_id')
                ->constrained()
                ->restrictOnDelete();
    
            $table->foreignId('bill_id')
                ->constrained()
                ->restrictOnDelete();
    
            $table->decimal('amount', 12, 2);
    
            $table->timestamps();
    
            $table->unique([
                'payment_id',
                'bill_id',
            ]);
        });
    
        DB::statement("
            ALTER TABLE payment_allocations
            ADD CONSTRAINT payment_allocations_amount_check
            CHECK (amount > 0)
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};

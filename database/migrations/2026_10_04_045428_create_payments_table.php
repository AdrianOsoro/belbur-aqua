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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
    
            $table->string('payment_number', 40)->unique();
    
            $table->foreignId('customer_id')
                ->constrained()
                ->restrictOnDelete();
    
            $table->foreignId('connection_id')
                ->nullable()
                ->constrained()
                ->restrictOnDelete();
    
            $table->decimal('amount', 12, 2);
    
            $table->string('method', 30);
    
            $table->string('transaction_reference', 100)
                ->nullable();
    
            $table->timestampTz('paid_at');
    
            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();
    
            $table->text('notes')->nullable();
    
            $table->timestamps();
        });
    
        DB::statement("
            ALTER TABLE payments
            ADD CONSTRAINT payments_amount_check
            CHECK (amount > 0)
        ");
    
        DB::statement("
            ALTER TABLE payments
            ADD CONSTRAINT payments_method_check
            CHECK (method IN ('MPESA', 'CASH', 'BANK', 'OTHER'))
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};

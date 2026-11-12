<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cash taken to the bank. Cash received less cash banked is the cash that should be on hand.
        Schema::create('cash_deposits', function (Blueprint $table) {
            $table->id();
            $table->date('deposited_on');
            $table->decimal('amount', 12, 2);
            $table->string('bank_reference', 100);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index('deposited_on');
        });
        DB::statement('ALTER TABLE cash_deposits ADD CONSTRAINT cash_deposits_amount_check CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_deposits');
    }
};

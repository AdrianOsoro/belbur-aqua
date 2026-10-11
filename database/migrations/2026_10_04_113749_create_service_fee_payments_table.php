<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_fee_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('service_fee_id')
                ->constrained()
                ->restrictOnDelete();

            $table->decimal('amount', 12, 2);

            $table->date('payment_date');

            $table->string('method', 20);

            $table->string('transaction_reference')
                ->nullable();

            $table->text('notes')
                ->nullable();

            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestampsTz();

            $table->index('payment_date');
            $table->index('transaction_reference');
        });

        DB::statement('
            ALTER TABLE service_fee_payments
            ADD CONSTRAINT service_fee_payments_amount_check
            CHECK (amount > 0)
        ');

        DB::statement("
            ALTER TABLE service_fee_payments
            ADD CONSTRAINT service_fee_payments_method_check
            CHECK (
                method IN (
                    'MPESA',
                    'CASH',
                    'BANK',
                    'OTHER'
                )
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('service_fee_payments');
    }
};

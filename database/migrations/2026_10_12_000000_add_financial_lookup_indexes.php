<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->index('bill_id', 'payment_allocations_bill_id_idx');
        });

        Schema::table('service_fee_payments', function (Blueprint $table) {
            $table->index(
                ['service_fee_id', 'payment_date', 'id'],
                'service_fee_payments_fee_date_id_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropIndex('payment_allocations_bill_id_idx');
        });

        Schema::table('service_fee_payments', function (Blueprint $table) {
            $table->dropIndex('service_fee_payments_fee_date_id_idx');
        });
    }
};

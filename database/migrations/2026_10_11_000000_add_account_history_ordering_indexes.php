<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index(
                ['customer_id', 'paid_at', 'id'],
                'payments_customer_paid_at_id_idx'
            );
        });

        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->index(
                [
                    'customer_id',
                    'adjustment_date',
                    'created_at',
                    'id',
                ],
                'account_adjustments_ledger_order_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(
                'payments_customer_paid_at_id_idx'
            );
        });

        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->dropIndex(
                'account_adjustments_ledger_order_idx'
            );
        });
    }
};

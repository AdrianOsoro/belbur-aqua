<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->index(
                ['customer_id', 'status'],
                'connections_customer_status_idx'
            );
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index(
                'customer_id',
                'payments_customer_id_idx'
            );
        });

        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->index(
                ['customer_id', 'type'],
                'account_adjustments_customer_type_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->dropIndex(
                'connections_customer_status_idx'
            );
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(
                'payments_customer_id_idx'
            );
        });

        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->dropIndex(
                'account_adjustments_customer_type_idx'
            );
        });
    }
};

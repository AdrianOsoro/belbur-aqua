<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->index('created_at');
            $table->index(['meter_installation_id', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index('paid_at');
        });

        Schema::table('connections', function (Blueprint $table) {
            $table->index('status');
            $table->index(['customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('meter_readings', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['meter_installation_id', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['paid_at']);
        });

        Schema::table('connections', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['customer_id', 'status']);
        });
    }
};

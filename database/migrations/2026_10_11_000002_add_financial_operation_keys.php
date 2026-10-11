<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['payments', 'account_adjustments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('operation_key', 100)->nullable()->unique();
                $table->string('operation_payload_hash', 64)->nullable();
            });
        }

        Schema::create('payment_allocation_operations', function (Blueprint $table) {
            $table->id();
            $table->string('operation_key', 100)->unique();
            $table->string('payload_hash', 64);
            $table->foreignId('payment_allocation_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocation_operations');

        foreach (['payments', 'account_adjustments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropUnique(['operation_key']);
                $table->dropColumn(['operation_key', 'operation_payload_hash']);
            });
        }
    }
};

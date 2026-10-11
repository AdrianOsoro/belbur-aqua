<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'payment_allocation_adjustments',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('payment_allocation_id')
                    ->constrained('payment_allocations')
                    ->restrictOnDelete();

                $table->decimal(
                    'previous_amount',
                    12,
                    2
                );

                $table->decimal(
                    'new_amount',
                    12,
                    2
                );

                $table->string(
                    'reason',
                    1000
                );

                $table->foreignId('adjusted_by')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->timestampsTz();

                $table->index([
                    'payment_allocation_id',
                    'created_at',
                ]);
            }
        );

        DB::statement('
            ALTER TABLE payment_allocation_adjustments
            ADD CONSTRAINT payment_allocation_adjustments_previous_nonnegative
            CHECK (previous_amount >= 0)
        ');

        DB::statement('
            ALTER TABLE payment_allocation_adjustments
            ADD CONSTRAINT payment_allocation_adjustments_new_nonnegative
            CHECK (new_amount >= 0)
        ');

        DB::statement('
            ALTER TABLE payment_allocation_adjustments
            ADD CONSTRAINT payment_allocation_adjustments_amounts_different
            CHECK (previous_amount <> new_amount)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'payment_allocation_adjustments'
        );
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE payment_allocations
             DROP CONSTRAINT payment_allocations_amount_check'
        );

        DB::statement(
            'ALTER TABLE payment_allocations
             ADD CONSTRAINT payment_allocations_amount_check
             CHECK (amount >= 0)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE payment_allocations
             DROP CONSTRAINT payment_allocations_amount_check'
        );

        DB::statement(
            'ALTER TABLE payment_allocations
             ADD CONSTRAINT payment_allocations_amount_check
             CHECK (amount > 0)'
        );
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bills and payments of the months before the app, from the Google Sheet (client, 26 Dec 2026), to look back on
 * and for the charts. Kept apart from bills and payments on purpose: what they left owing is already in each
 * customer's opening balance, so no balance, reminder or disconnection may ever count them (App\Queries\SheetHistory).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->date('billing_period');
            $table->date('billed_on');
            $table->date('due_on')->nullable();
            $table->decimal('previous_reading', 14, 4)->nullable();
            $table->decimal('current_reading', 14, 4)->nullable();
            $table->decimal('consumption', 14, 4);
            $table->decimal('consumption_charge', 14, 2);
            $table->decimal('total_charges', 14, 2);
            $table->decimal('unpaid', 14, 2); // still owed when the app took over (oldest bill paid first)
            $table->timestamp('created_at');
            $table->unique(['connection_id', 'billing_period']);
            $table->index(['customer_id', 'billing_period']);
            $table->index('billing_period');
        });
        DB::statement('ALTER TABLE sheet_bills ADD CONSTRAINT sheet_bills_unpaid_check CHECK (unpaid >= 0 AND unpaid <= GREATEST(total_charges, 0))');
        DB::statement('ALTER TABLE sheet_bills ADD CONSTRAINT sheet_bills_period_check CHECK (EXTRACT(DAY FROM billing_period) = 1)');

        Schema::create('sheet_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('paid_on');
            $table->decimal('amount', 14, 2);
            $table->string('reference', 100)->nullable();
            $table->date('for_month')->nullable();
            $table->boolean('date_corrected')->default(false); // the Sheet had the wrong year
            $table->timestamp('created_at');
            $table->index(['customer_id', 'paid_on']);
            $table->index('paid_on');
        });
        DB::statement('ALTER TABLE sheet_payments ADD CONSTRAINT sheet_payments_amount_check CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_payments');
        Schema::dropIfExists('sheet_bills');
    }
};

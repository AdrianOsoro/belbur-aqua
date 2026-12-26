<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rest of what the Google Sheet recorded before the app (client, 26 Dec 2026): connection fees and what was paid
 * towards them, the texts it sent, water turned off and on, and meters changed; and each bill's arrears, total due and
 * paid, as the Sheet showed them. To look back on, apart from the accounts like sheet_bills: no balance, charge or
 * text comes from these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sheet_bills', function (Blueprint $table) {
            $table->decimal('arrears', 14, 2)->nullable();
            $table->decimal('total_due', 14, 2)->nullable();
            $table->decimal('paid_amount', 14, 2)->nullable();
        });
        Schema::create('sheet_connection_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete(); // null: not a customer in the app
            $table->string('name', 255);
            $table->decimal('required', 14, 2);
            $table->decimal('paid', 14, 2);
            $table->string('status', 255)->nullable(); // in the Sheet's words
            $table->timestamp('created_at');
            $table->index('customer_id');
        });
        Schema::create('sheet_connection_fee_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sheet_connection_fee_id')->constrained()->cascadeOnDelete();
            $table->date('paid_on')->nullable(); // null: the Sheet has no usable date
            $table->decimal('amount', 14, 2); // negative: a refund
            $table->string('method', 50)->nullable();
            $table->text('notes')->nullable();
            $table->index('sheet_connection_fee_id');
        });
        Schema::create('sheet_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->timestamp('sent_at');
            $table->string('kind', 20); // bill or announcement
            $table->string('phone', 30)->nullable();
            $table->text('body');
            $table->index(['customer_id', 'sent_at']);
        });
        Schema::create('sheet_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // disconnected, reconnected or meter
            $table->date('happened_on');
            $table->text('detail')->nullable();
            $table->index(['customer_id', 'happened_on']);
        });
    }

    public function down(): void
    {
        foreach (['sheet_events', 'sheet_messages', 'sheet_connection_fee_payments', 'sheet_connection_fees'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('sheet_bills', fn (Blueprint $table) => $table->dropColumn(['arrears', 'total_due', 'paid_amount']));
    }
};

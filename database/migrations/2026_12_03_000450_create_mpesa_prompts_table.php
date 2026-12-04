<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each "enter your M-Pesa PIN" prompt (Daraja M-Pesa Express / STK push) sent to a customer's phone, and what
        // became of it. The money itself is filed in mpesa_transactions like every M-Pesa payment (keyed on the
        // receipt), so a prompt never records anything twice; this row only links to it.
        Schema::create('mpesa_prompts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            // The number the prompt went to (the customer's phone on file when it was sent), as 2547XXXXXXXX.
            $table->string('phone', 15);
            $table->string('account_reference', 12);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            $table->string('merchant_request_id', 100)->nullable();
            // Safaricom's id for the request: what its callback and the status query name. Unique, so a callback is
            // matched to exactly one prompt.
            $table->string('checkout_request_id', 100)->nullable()->unique();
            $table->string('result_code', 20)->nullable();
            $table->string('result_desc', 500)->nullable();
            $table->string('mpesa_receipt', 20)->nullable();
            $table->foreignId('mpesa_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('callback_received_at')->nullable();
            $table->timestampTz('last_queried_at')->nullable();
            $table->unsignedSmallInteger('query_attempts')->default(0);
            $table->timestampTz('resolved_at')->nullable();
            // Safaricom gave no answer when it was sent (timeout, dropped connection): it may still have reached the
            // phone, so it counts toward the day's limit and staff are warned before sending another.
            $table->boolean('unanswered_send')->default(false);
            $table->timestampsTz();

            $table->index(['customer_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE mpesa_prompts ADD CONSTRAINT mpesa_prompts_status_check CHECK (status IN ('PENDING', 'PAID', 'CANCELLED', 'FAILED', 'TIMED_OUT'))");
        // M-Pesa Express takes whole shillings only.
        DB::statement('ALTER TABLE mpesa_prompts ADD CONSTRAINT mpesa_prompts_amount_check CHECK (amount >= 1 AND amount = TRUNC(amount))');
        // One prompt waiting at a time per customer, held by the database: two clicks at once cannot send two.
        DB::statement("CREATE UNIQUE INDEX mpesa_prompts_one_pending ON mpesa_prompts (customer_id) WHERE status = 'PENDING'");
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_prompts');
    }
};

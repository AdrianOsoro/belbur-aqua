<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An uploaded M-Pesa Paybill statement.
        Schema::create('mpesa_imports', function (Blueprint $table) {
            $table->id();
            $table->string('file_name');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->jsonb('summary')->nullable();
            $table->timestamps();
        });

        // Every M-Pesa payment the app has seen, from a statement or a Safaricom notification, and what
        // became of it. One row per M-Pesa receipt (trans_id).
        Schema::create('mpesa_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20); // STATEMENT | C2B
            $table->foreignId('import_id')->nullable()->constrained('mpesa_imports')->nullOnDelete();
            $table->unsignedInteger('source_row')->nullable();
            $table->string('trans_id', 20)->unique();
            $table->decimal('amount', 12, 2);
            $table->timestamp('paid_at');
            $table->string('account_reference', 100)->nullable();
            $table->string('payer', 150)->nullable();
            $table->string('status', 20);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->jsonb('raw')->nullable();
            $table->timestamps();

            $table->index(['status', 'paid_at']);
            $table->index(['import_id', 'source_row']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE mpesa_transactions ADD CONSTRAINT mpesa_transactions_status_check CHECK (status IN ('MATCHED', 'NEEDS_REVIEW', 'RECORDED', 'ALREADY_RECORDED', 'IGNORED'))");
            DB::statement('ALTER TABLE mpesa_transactions ADD CONSTRAINT mpesa_transactions_amount_check CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_transactions');
        Schema::dropIfExists('mpesa_imports');
    }
};

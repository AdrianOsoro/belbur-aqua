<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The business's bank accounts, whose statements are held against the cash deposits and bank payments
        // recorded. column_mapping: the columns staff chose once for a statement layout the app does not know.
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('bank', 20)->nullable();
            $table->string('account_number', 40)->nullable();
            $table->jsonb('column_mapping')->nullable();
            $table->timestamps();
        });

        // One uploaded statement file (its lines are kept once, in bank_statement_lines).
        Schema::create('bank_statement_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
            $table->string('file_name');
            $table->string('format', 20);
            $table->date('first_date');
            $table->date('last_date');
            $table->decimal('opening_balance', 14, 2);
            $table->decimal('closing_balance', 14, 2);
            $table->unsignedInteger('lines_read');
            $table->unsignedInteger('lines_new');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // A statement line, kept once however many statements show it. amount: money in positive, money out negative.
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('import_id')->constrained('bank_statement_imports')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->unsignedInteger('source_row');
            $table->date('posted_on');
            $table->date('value_date')->nullable();
            $table->text('description');
            $table->string('reference', 100)->nullable();
            // The reference as compared ('' when none): part of the line's identity, so never null.
            $table->string('reference_key', 100)->default('');
            $table->decimal('amount', 14, 2);
            $table->decimal('balance', 14, 2);
            $table->string('kind', 10);
            // A match staff confirmed (or a payment recorded from this line). One line, one record.
            $table->foreignId('cash_deposit_id')->nullable()->unique()->constrained('cash_deposits')->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            // Re-importing a statement, or one that overlaps an earlier one, must not count a line twice. The
            // running balance tells apart two same-day deposits of the same amount with no reference.
            $table->unique(['bank_account_id', 'posted_on', 'amount', 'reference_key', 'balance'], 'bank_statement_lines_identity');
            $table->index('posted_on');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE bank_statement_lines ADD CONSTRAINT bank_statement_lines_kind_check CHECK (kind IN ('CREDIT', 'DEBIT', 'CHARGE', 'INTEREST'))");
            DB::statement('ALTER TABLE bank_statement_lines ADD CONSTRAINT bank_statement_lines_amount_check CHECK (amount <> 0)');
            // Only money in is matched to a deposit or a payment, and to one of them, not both.
            DB::statement('ALTER TABLE bank_statement_lines ADD CONSTRAINT bank_statement_lines_link_check CHECK ((cash_deposit_id IS NULL OR payment_id IS NULL) AND (amount > 0 OR (cash_deposit_id IS NULL AND payment_id IS NULL)))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statement_imports');
        Schema::dropIfExists('bank_accounts');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A meter reading recorded by mistake and taken back, with the bill it made (ReadingReversalService). The
        // reading and bill leave their own tables and are kept here whole, so every balance, report and "already
        // billed" check is right without knowing about reversals: over 350 queries read those two tables, and one
        // that forgot to leave a reversed bill out would have charged a customer for it.
        Schema::create('reading_reversals', function (Blueprint $table) {
            $table->id();
            // The ids they had. Not foreign keys: the rows are gone, and ids are never used again.
            $table->unsignedBigInteger('meter_reading_id')->unique();
            $table->unsignedBigInteger('bill_id')->nullable()->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('connection_id')->constrained()->restrictOnDelete();
            $table->foreignId('meter_installation_id')->constrained()->restrictOnDelete();
            $table->string('reading_purpose', 20);
            $table->date('billing_period');
            $table->date('reading_date');
            $table->decimal('reading_value', 12, 4);
            $table->string('bill_number', 40)->nullable();
            $table->decimal('total_charges', 12, 2)->nullable();
            // Payments that were on the bill, given back to the account.
            $table->decimal('released_amount', 12, 2)->default(0);
            // A text about the bill had already gone out: the office has to tell the customer.
            $table->boolean('customer_texted')->default(false);
            // Every row removed, as it was: values as strings, so ledger-seal still finds the sealed bill unchanged.
            $table->jsonb('snapshot');
            $table->string('reason', 500);
            $table->foreignId('reversed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('reversed_at');
            $table->index(['connection_id', 'billing_period']);
        });
        DB::statement('ALTER TABLE reading_reversals ADD CONSTRAINT reading_reversals_bill_whole_check CHECK ((bill_id IS NULL) = (bill_number IS NULL) AND (bill_id IS NULL) = (total_charges IS NULL))');
        // What bill-checker found wrong with a reversal itself (its bill is gone, so not in bill_check_findings).
        // Replaced as a whole on each run, as that table is.
        Schema::create('reversal_check_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reading_reversal_id')->constrained()->cascadeOnDelete();
            // Several charges of one kept bill can be wrong: numbered, so each has a reference that stays the same.
            $table->unsignedSmallInteger('position');
            $table->string('check', 30);
            $table->string('expected', 100);
            $table->string('actual', 100);
            $table->timestampTz('found_at');
            $table->unique(['reading_reversal_id', 'position']);
        });
    }

    public function down(): void
    {
        // Rolling back would lose the only copy of what was reversed.
        if (DB::table('reading_reversals')->exists()) {
            throw new RuntimeException('reading_reversals holds reversed readings and bills: export them before removing the table.');
        }
        Schema::dropIfExists('reversal_check_findings');
        Schema::dropIfExists('reading_reversals');
    }
};

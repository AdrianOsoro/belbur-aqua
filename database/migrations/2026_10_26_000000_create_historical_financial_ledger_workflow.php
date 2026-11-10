<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_financial_ledger_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->char('source_manifest_hash', 64);
            $table->char('configuration_hash', 64)->nullable();
            $table->char('plan_hash', 64);
            $table->string('reason', 1000);
            $table->timestampTz('approved_at');
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->unique(['batch_id', 'plan_hash', 'approved_by'], 'historical_fin_ledger_approval_plan_unique');
        });

        Schema::create('historical_financial_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->foreignId('source_financial_row_id')->constrained('customer_import_financial_rows')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->string('legacy_customer_id', 100)->nullable()->index();
            $table->string('source_sheet', 50);
            $table->unsignedInteger('source_row');
            $table->string('entry_type', 40);
            $table->string('review_status', 32)->default('NEEDS_REVIEW');
            $table->char('source_key', 64)->unique();
            $table->char('source_fingerprint', 64);
            $table->text('source_evidence');
            $table->text('reviewed_evidence');
            $table->date('effective_date')->nullable();
            $table->date('billing_period')->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestampsTz();
            $table->index(['batch_id', 'review_status', 'source_sheet', 'source_row'], 'historical_fin_entries_batch_review_idx');
            $table->index(['customer_id', 'effective_date', 'id'], 'historical_fin_entries_customer_date_idx');
        });

        Schema::create('historical_financial_migration_config_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('edited_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->date('final_legacy_billing_month')->nullable();
            $table->date('first_belbur_billing_month')->nullable();
            $table->date('cutover_effective_date')->nullable();
            $table->jsonb('field_mappings');
            $table->char('config_hash', 64);
            $table->timestampsTz();
            $table->unique(['batch_id', 'revision_number'], 'historical_fin_config_revision_unique');
        });

        Schema::create('historical_connection_cutover_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->foreignId('connection_id')->constrained('connections')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('edited_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->decimal('opening_reading', 12, 4);
            $table->date('reading_date');
            $table->boolean('billing_eligible')->default(false);
            $table->char('cutover_hash', 64);
            $table->timestampsTz();
            $table->unique(['batch_id', 'connection_id', 'revision_number'], 'historical_connection_cutover_revision_unique');
        });

        Schema::create('historical_financial_entry_review_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id')->constrained('historical_financial_entries')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->string('decision', 24);
            $table->string('reason', 1000);
            $table->char('decision_hash', 64);
            $table->timestampsTz();
            $table->unique(['entry_id', 'revision_number'], 'historical_fin_entry_review_revision_unique');
        });

        Schema::create('historical_financial_allocation_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_entry_id')->constrained('historical_financial_entries')->restrictOnDelete();
            $table->foreignId('target_entry_id')->nullable()->constrained('historical_financial_entries')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->string('decision', 24);
            $table->decimal('amount', 14, 2)->nullable();
            $table->string('reason', 1000);
            $table->char('decision_hash', 64);
            $table->timestampsTz();
            $table->unique(['receipt_entry_id', 'target_entry_id', 'revision_number'], 'historical_fin_alloc_decision_revision_unique');
        });

        Schema::create('historical_financial_duplicate_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('first_entry_id')->constrained('historical_financial_entries')->restrictOnDelete();
            $table->foreignId('second_entry_id')->constrained('historical_financial_entries')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->string('decision', 32);
            $table->string('reason', 1000);
            $table->char('decision_hash', 64);
            $table->timestampsTz();
            $table->unique(['first_entry_id', 'second_entry_id', 'revision_number'], 'historical_fin_duplicate_revision_unique');
        });

        Schema::create('historical_financial_reconciliation_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->unsignedInteger('revision_number');
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->char('source_manifest_hash', 64);
            $table->text('report');
            $table->char('report_hash', 64);
            $table->timestampsTz();
            $table->unique(['batch_id', 'revision_number'], 'historical_fin_reconciliation_revision_unique');
        });

        Schema::create('historical_financial_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->unsignedBigInteger('sequence_number');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 48);
            $table->string('subject_type', 48)->nullable();
            $table->string('subject_key', 120)->nullable();
            $table->jsonb('metadata');
            $table->char('previous_hash', 64)->nullable();
            $table->char('event_hash', 64)->unique();
            $table->timestampTz('recorded_at');
            $table->unique(['batch_id', 'sequence_number'], 'historical_fin_audit_sequence_unique');
        });

        DB::statement("ALTER TABLE historical_financial_entries ADD CONSTRAINT historical_fin_entry_type_check CHECK (entry_type IN ('HISTORICAL_BILL', 'HISTORICAL_RECEIPT', 'HISTORICAL_FEE_ASSESSMENT', 'HISTORICAL_FEE_PAYMENT', 'HISTORICAL_RECONNECTION_EVIDENCE', 'HISTORICAL_ADJUSTMENT_EVIDENCE', 'CUTOVER_BALANCE_EVIDENCE'))");
        DB::statement("ALTER TABLE historical_financial_entries ADD CONSTRAINT historical_fin_review_status_check CHECK (review_status IN ('NEEDS_REVIEW', 'READY', 'WITHHELD', 'RECONCILED', 'DUPLICATE_REVIEW', 'UNALLOCATED'))");
        DB::statement('ALTER TABLE historical_financial_entries ADD CONSTRAINT historical_fin_source_row_check CHECK (source_row > 0)');
        DB::statement('ALTER TABLE historical_financial_migration_config_revisions ADD CONSTRAINT historical_fin_config_revision_check CHECK (revision_number > 0)');
        DB::statement("ALTER TABLE historical_financial_entry_review_decisions ADD CONSTRAINT historical_fin_entry_review_decision_check CHECK (revision_number > 0 AND decision IN ('READY', 'WITHHELD', 'NEEDS_REVIEW'))");
        DB::statement('ALTER TABLE historical_connection_cutover_revisions ADD CONSTRAINT historical_connection_cutover_revision_check CHECK (revision_number > 0 AND opening_reading >= 0)');
        DB::statement("ALTER TABLE historical_financial_allocation_decisions ADD CONSTRAINT historical_fin_allocation_decision_check CHECK (decision IN ('PROPOSED', 'APPROVED', 'REJECTED', 'UNAPPLIED') AND (amount IS NULL OR amount > 0) AND (decision NOT IN ('PROPOSED', 'APPROVED') OR (target_entry_id IS NOT NULL AND amount IS NOT NULL)) AND (decision <> 'UNAPPLIED' OR (target_entry_id IS NULL AND amount IS NULL)))");
        DB::statement('ALTER TABLE historical_financial_allocation_decisions ADD CONSTRAINT historical_fin_allocation_not_self_check CHECK (target_entry_id IS NULL OR target_entry_id <> receipt_entry_id)');
        DB::statement("ALTER TABLE historical_financial_duplicate_decisions ADD CONSTRAINT historical_fin_duplicate_decision_check CHECK (decision IN ('DISTINCT_LEGITIMATE', 'CONFIRMED_DUPLICATE', 'UNRESOLVED') AND first_entry_id < second_entry_id)");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_historical_financial_ledger_mutation() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Historical financial ledger and audit evidence are append-only.' USING ERRCODE = '23514';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        foreach ([
            'historical_financial_entries', 'historical_financial_migration_config_revisions',
            'historical_connection_cutover_revisions', 'historical_financial_entry_review_decisions',
            'historical_financial_allocation_decisions', 'historical_financial_duplicate_decisions',
            'historical_financial_reconciliation_reports', 'historical_financial_audit_events',
        ] as $table) {
            DB::statement("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION reject_historical_financial_ledger_mutation()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION reject_historical_financial_ledger_mutation()");
        }
    }

    public function down(): void
    {
        foreach ([
            'historical_financial_entries', 'historical_financial_migration_config_revisions',
            'historical_connection_cutover_revisions', 'historical_financial_entry_review_decisions',
            'historical_financial_allocation_decisions', 'historical_financial_duplicate_decisions',
            'historical_financial_reconciliation_reports', 'historical_financial_audit_events',
        ] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Historical financial migration evidence exists. Use a reviewed forward migration instead of dropping it.');
            }
        }

        foreach ([
            'historical_financial_audit_events', 'historical_financial_reconciliation_reports',
            'historical_financial_duplicate_decisions', 'historical_financial_allocation_decisions', 'historical_financial_entry_review_decisions',
            'historical_connection_cutover_revisions', 'historical_financial_migration_config_revisions', 'historical_financial_entries',
        ] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_no_truncate ON {$table}");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_append_only ON {$table}");
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS reject_historical_financial_ledger_mutation()');
    }
};

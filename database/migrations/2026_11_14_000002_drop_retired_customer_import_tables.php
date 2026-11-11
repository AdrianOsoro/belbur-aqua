<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops what is left of the staged customer import retired in November 2026 (code preserved in
 * Git at commit 983d2e2): its identity, service-import and historical-financial tables with their
 * immutability triggers and functions, the customers.migration_hold column, and two unused
 * columns on customer_import_batches.
 *
 * IRREVERSIBLE FOR DATA: the dropped tables held the retired workflow's append-only records.
 * Take a database backup before running this in production if those records may be needed.
 * down() restores the dropped columns (empty) but not the tables or their rows.
 *
 * Every drop uses IF EXISTS: the historical-financial tables differ between environments (one
 * set came from a migration deleted in 641839c, another from a migration never committed).
 */
return new class extends Migration
{
    private const TABLES = [
        // 2026_10_19_000001 / 000002 and 2026_10_20_000000: customer identity plans and execution.
        'customer_identity_outcomes', 'customer_identity_reconciliations', 'customer_identity_permits',
        'customer_identity_local_authorizations', 'customer_identity_approvals', 'customer_identity_bindings',
        'customer_import_events', 'customer_import_run_items', 'customer_import_runs',
        // 2026_10_24_000000: staged service import.
        'customer_service_import_reconciliations', 'customer_service_import_outcomes', 'customer_service_import_approvals',
        'customer_service_import_items', 'customer_service_import_plans',
        // 2026_10_25_000000: financial rows of an upload.
        'customer_import_financial_row_revisions', 'customer_import_financial_rows',
        // Historical financial ledger (deleted 2026_10_26_000000 migration).
        'historical_financial_audit_events', 'historical_financial_reconciliation_reports',
        'historical_financial_duplicate_decisions', 'historical_financial_allocation_decisions',
        'historical_financial_entry_review_decisions', 'historical_connection_cutover_revisions',
        'historical_financial_migration_config_revisions', 'historical_financial_entries',
        'historical_financial_ledger_approvals',
        // Historical financial evidence (uncommitted 2026_10_25_000000_create_historical_financial_evidence_ledger).
        'historical_financial_reviews', 'historical_financial_reconciliations', 'historical_financial_evidence',
        'historical_financial_batches',
    ];

    private const FUNCTIONS = [
        'prevent_customer_identity_plan_mutation', 'prevent_customer_migration_hold_release',
        'customer_identity_source_failed', 'customer_identity_item_ids_valid', 'customer_identity_report_valid',
        'customer_identity_evidence_json', 'customer_identity_evidence_hash', 'customer_identity_selection_hash',
        'customer_identity_verified_bindings', 'customer_identity_pilot_proven', 'customer_identity_passed_pilot',
        'customer_identity_local_grant_allowed', 'customer_identity_execution_context_allowed',
        'enforce_customer_identity_permit_evidence', 'enforce_customer_identity_reconciliation_evidence',
        'enforce_customer_identity_binding_execution_proof', 'enforce_customer_identity_outcome_execution_proof',
        'prevent_customer_service_import_mutation', 'enforce_customer_service_import_approval',
        'customer_service_import_context_valid', 'enforce_customer_service_import_outcome',
        'enforce_customer_service_import_reconciliation',
        'enforce_customer_service_import_connection', 'enforce_customer_service_import_installation',
        'enforce_customer_service_import_status_event',
        'reject_historical_financial_ledger_mutation', 'prevent_historical_financial_evidence_mutation',
    ];

    /** Recorded as run in some databases although its file was never committed. */
    private const ORPHANED_MIGRATION = '2026_10_25_000000_create_historical_financial_evidence_ledger';

    public function up(): void
    {
        // One statement, so foreign keys between the retired tables need no ordering. It fails
        // (rather than cascading) if a live table were ever made to reference one of them.
        DB::statement('DROP TABLE IF EXISTS '.implode(', ', self::TABLES));

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS customer_migration_hold_no_release ON customers');
            foreach (self::FUNCTIONS as $function) {
                DB::statement("DROP FUNCTION IF EXISTS {$function}");
            }
        }

        Schema::table('customer_import_rows', function (Blueprint $table) {
            // Only existed for composite foreign keys from the retired run items; id is the primary key.
            $table->dropUnique('customer_import_rows_identity_id_batch_unique');
        });

        Schema::table('customer_import_batches', function (Blueprint $table) {
            $table->dropColumn(['financial_manifest_hash', 'financial_summary']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('migration_hold');
            // Still used by the importer's exact phone lookup; renamed away from the retired workflow.
            $table->renameIndex('customers_identity_phone_idx', 'customers_phone_idx');
        });

        DB::table('migrations')->where('migration', self::ORPHANED_MIGRATION)->delete();
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->renameIndex('customers_phone_idx', 'customers_identity_phone_idx');
            $table->boolean('migration_hold')->default(false);
        });

        Schema::table('customer_import_batches', function (Blueprint $table) {
            $table->char('financial_manifest_hash', 64)->nullable()->after('manifest_hash');
            $table->jsonb('financial_summary')->nullable()->after('summary');
        });

        Schema::table('customer_import_rows', function (Blueprint $table) {
            $table->unique(['id', 'batch_id'], 'customer_import_rows_identity_id_batch_unique');
        });

        // The retired tables and their records are not recreated.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('migration_hold')->default(false);
            $table->index('phone', 'customers_identity_phone_idx');
        });
        // This structural index enables ownership FKs without changing any Phase 1 evidence.
        Schema::table('customer_import_rows', function (Blueprint $table) {
            $table->unique(['id', 'batch_id'], 'customer_import_rows_identity_id_batch_unique');
        });

        Schema::create('customer_import_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('batch_id')->constrained('customer_import_batches')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('stage', 20)->default('IDENTITY');
            $table->string('status', 20)->default('PLANNED');
            $table->boolean('execution_enabled')->default(false);
            $table->boolean('database_checked')->default(true);
            $table->string('source_system', 64);
            $table->string('policy_version', 50);
            $table->char('source_checksum', 64);
            $table->char('source_manifest_hash', 64);
            $table->char('plan_hash', 64)->index();
            $table->string('proposed_customer_status', 20);
            $table->jsonb('summary');
            $table->timestamps();
            $table->unique(['id', 'batch_id']);
            $table->index(['batch_id', 'created_at', 'id']);
        });
        Schema::create('customer_import_run_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_id');
            $table->uuid('batch_id');
            $table->unsignedBigInteger('source_row_id');
            $table->unsignedInteger('source_row');
            $table->string('legacy_customer_id', 50)->nullable()->index();
            $table->string('identity_readiness', 20);
            $table->char('identity_fingerprint', 64);
            $table->char('payload_hash', 64);
            $table->char('operation_key', 64)->nullable()->index();
            $table->text('identity_payload');
            $table->jsonb('issues');
            $table->string('service_category', 20);
            $table->string('execution_state', 20)->default('NOT_ENABLED');
            $table->timestamps();
            $table->foreign(['run_id', 'batch_id'])->references(['id', 'batch_id'])->on('customer_import_runs')->restrictOnDelete();
            $table->foreign(['source_row_id', 'batch_id'])->references(['id', 'batch_id'])->on('customer_import_rows')->restrictOnDelete();
            $table->unique(['run_id', 'source_row_id']);
            $table->index(['run_id', 'identity_readiness', 'source_row']);
        });
        // Reserved provenance for A.2. No application code inserts bindings in A.1.
        Schema::create('customer_identity_bindings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('source_system', 64);
            $table->string('legacy_customer_id', 50);
            $table->char('operation_key', 64)->unique();
            $table->char('identity_fingerprint', 64);
            $table->char('payload_hash', 64);
            $table->foreignId('customer_id')->unique()->constrained('customers')->restrictOnDelete();
            $table->foreignId('run_item_id')->constrained('customer_import_run_items')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('applied_at');
            $table->timestamps();
            $table->unique(['source_system', 'legacy_customer_id']);
        });
        Schema::create('customer_import_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_id');
            $table->uuid('batch_id');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('event_type', 50);
            $table->jsonb('metadata');
            $table->timestamps();
            $table->foreign(['run_id', 'batch_id'])->references(['id', 'batch_id'])->on('customer_import_runs')->restrictOnDelete();
            $table->index(['run_id', 'created_at']);
        });

        DB::statement("ALTER TABLE customer_import_runs ADD CONSTRAINT customer_identity_runs_planning_only CHECK (stage = 'IDENTITY' AND status = 'PLANNED' AND execution_enabled = false AND database_checked = true AND proposed_customer_status IN ('ACTIVE', 'INACTIVE'))");
        DB::statement("ALTER TABLE customer_import_run_items ADD CONSTRAINT customer_identity_items_readiness CHECK (identity_readiness IN ('READY', 'REVIEW_REQUIRED', 'BLOCKED') AND execution_state = 'NOT_ENABLED' AND service_category IN ('READY', 'DEFERRED', 'CONFLICT', 'IDENTICAL_RETRY') AND source_row > 0)");
        DB::statement("CREATE UNIQUE INDEX customer_identity_ready_operation_unique ON customer_import_run_items (run_id, operation_key) WHERE identity_readiness = 'READY'");
        DB::statement("ALTER TABLE customer_import_run_items ADD CONSTRAINT customer_identity_ready_key_required CHECK (identity_readiness <> 'READY' OR (legacy_customer_id IS NOT NULL AND operation_key IS NOT NULL))");
        foreach (['source_checksum', 'source_manifest_hash', 'plan_hash'] as $column) {
            DB::statement("ALTER TABLE customer_import_runs ADD CONSTRAINT customer_identity_runs_{$column}_hex CHECK ({$column} ~ '^[a-f0-9]{64}$')");
        }
        DB::statement("ALTER TABLE customer_import_runs ADD CONSTRAINT customer_identity_summary_valid CHECK (jsonb_typeof(summary) = 'object' AND jsonb_exists_all(summary, ARRAY['total','ready','review_required','blocked','source_ready']) AND (summary->>'total')::bigint = (summary->>'ready')::bigint + (summary->>'review_required')::bigint + (summary->>'blocked')::bigint AND (summary->>'ready')::bigint >= 0 AND (summary->>'review_required')::bigint >= 0 AND (summary->>'blocked')::bigint >= 0 AND (summary->>'source_ready')::bigint BETWEEN 0 AND (summary->>'total')::bigint)");
        foreach (['total', 'ready', 'review_required', 'blocked', 'source_ready'] as $key) {
            DB::statement("ALTER TABLE customer_import_runs ADD CONSTRAINT customer_identity_summary_{$key}_integer CHECK (jsonb_typeof(summary->'{$key}') = 'number' AND (summary->>'{$key}') ~ '^[0-9]+$' AND summary->'{$key}' <> 'null'::jsonb)");
        }
        foreach (['customer_import_run_items', 'customer_identity_bindings'] as $table) {
            foreach (['identity_fingerprint', 'payload_hash', 'operation_key'] as $column) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_hex CHECK ({$column} ~ '^[a-f0-9]{64}$')");
            }
        }
        DB::statement("ALTER TABLE customer_import_run_items ADD CONSTRAINT customer_identity_item_issues_array CHECK (jsonb_typeof(issues) = 'array')");
        // A.2 must explicitly replace this constraint together with a reviewed executor.
        DB::statement('ALTER TABLE customer_identity_bindings ADD CONSTRAINT customer_identity_bindings_not_enabled CHECK (false)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_customer_identity_plan_mutation() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Identity planning evidence is immutable; prepare a new plan.' USING ERRCODE = '55000';
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION prevent_customer_migration_hold_release() RETURNS trigger AS $$
            BEGIN
                IF OLD.migration_hold AND NOT NEW.migration_hold THEN
                    RAISE EXCEPTION 'Migration hold release is unavailable in Stage A.1.' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_migration_hold_no_release BEFORE UPDATE OF migration_hold ON customers
                FOR EACH ROW EXECUTE FUNCTION prevent_customer_migration_hold_release();
            SQL);
        foreach (['customer_import_runs', 'customer_import_run_items', 'customer_identity_bindings', 'customer_import_events'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
        }
    }

    public function down(): void
    {
        foreach (['customer_import_runs', 'customer_import_run_items', 'customer_identity_bindings', 'customer_import_events'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Identity planning evidence exists. Use a reviewed forward migration or backup plan.');
            }
        }
        if (DB::table('customers')->where('migration_hold', true)->exists()) {
            throw new RuntimeException('Held customers exist. Removing migration protection requires a reviewed forward migration.');
        }
        Schema::dropIfExists('customer_import_events');
        Schema::dropIfExists('customer_identity_bindings');
        Schema::dropIfExists('customer_import_run_items');
        Schema::dropIfExists('customer_import_runs');
        DB::statement('DROP FUNCTION IF EXISTS prevent_customer_identity_plan_mutation()');
        DB::statement('DROP TRIGGER IF EXISTS customer_migration_hold_no_release ON customers');
        DB::statement('DROP FUNCTION IF EXISTS prevent_customer_migration_hold_release()');
        Schema::table('customer_import_rows', fn (Blueprint $table) => $table->dropUnique('customer_import_rows_identity_id_batch_unique'));
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex('customers_identity_phone_idx');
            $table->dropColumn('migration_hold');
        });
    }
};

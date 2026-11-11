<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Structural ownership key only; A.1 evidence and execution states stay unchanged.
        Schema::table('customer_import_run_items', function (Blueprint $table) {
            $table->unique(['id', 'run_id'], 'customer_import_run_items_identity_id_run_unique');
        });

        Schema::create('customer_identity_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->constrained('customer_import_runs')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->char('plan_hash', 64);
            $table->string('execution_policy_version', 50);
            $table->text('reason');
            $table->boolean('acknowledged');
            $table->timestampTz('approved_at');
            $table->timestampTz('expires_at');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->unique('run_id');
            $table->unique(['id', 'run_id'], 'customer_identity_approvals_id_run_unique');
        });
        DB::statement('ALTER TABLE customer_identity_approvals ADD CONSTRAINT customer_identity_approvals_acknowledged CHECK (acknowledged = true)');
        DB::statement("ALTER TABLE customer_identity_approvals ADD CONSTRAINT customer_identity_approvals_plan_hash_hex CHECK (plan_hash ~ '^[a-f0-9]{64}$')");
        DB::statement('ALTER TABLE customer_identity_approvals ADD CONSTRAINT customer_identity_approvals_expiry CHECK (expires_at > approved_at)');

        Schema::table('customer_identity_bindings', function (Blueprint $table) {
            // CHECK, rather than column NOT NULL, preserves the A.1 raw-insert SQLSTATE 23514.
            $table->uuid('run_id')->nullable();
            $table->uuid('approval_id')->nullable();
            $table->foreign(['run_item_id', 'run_id'], 'customer_identity_bindings_item_run_foreign')
                ->references(['id', 'run_id'])->on('customer_import_run_items')->restrictOnDelete();
            $table->foreign(['approval_id', 'run_id'], 'customer_identity_bindings_approval_run_foreign')
                ->references(['id', 'run_id'])->on('customer_identity_approvals')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE customer_identity_bindings ADD CONSTRAINT customer_identity_bindings_execution_proof_required CHECK (run_id IS NOT NULL AND approval_id IS NOT NULL)');

        Schema::create('customer_identity_outcomes', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_id');
            $table->unsignedBigInteger('run_item_id');
            $table->uuid('approval_id');
            $table->foreignUuid('binding_id')->nullable()->constrained('customer_identity_bindings')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->string('outcome', 20);
            $table->string('code', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->foreign(['run_item_id', 'run_id'], 'customer_identity_outcomes_item_run_foreign')
                ->references(['id', 'run_id'])->on('customer_import_run_items')->restrictOnDelete();
            $table->foreign(['approval_id', 'run_id'], 'customer_identity_outcomes_approval_run_foreign')
                ->references(['id', 'run_id'])->on('customer_identity_approvals')->restrictOnDelete();
            $table->unique(['approval_id', 'run_item_id'], 'customer_identity_outcomes_approval_item_unique');
        });
        DB::statement("ALTER TABLE customer_identity_outcomes ADD CONSTRAINT customer_identity_outcomes_kind CHECK (outcome IN ('CREATED', 'IDENTICAL_RETRY', 'CONFLICT', 'SKIPPED'))");
        DB::statement("ALTER TABLE customer_identity_outcomes ADD CONSTRAINT customer_identity_outcomes_success_references CHECK ((outcome IN ('CREATED', 'IDENTICAL_RETRY') AND binding_id IS NOT NULL AND customer_id IS NOT NULL) OR (outcome IN ('CONFLICT', 'SKIPPED') AND binding_id IS NULL AND customer_id IS NULL))");

        // A parent executor must hard-gate the application and actual database to synthetic
        // tests, freshly authorize each row, then set this GUC transaction-locally. These
        // proofs are a database backstop, not an application flag or an executor entry point.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_customer_identity_binding_execution_proof() RETURNS trigger AS $$
            DECLARE
                approval_starts_at timestamptz;
                approval_ends_at timestamptz;
            BEGIN
                IF current_database() IS DISTINCT FROM 'belbur_aqua_test'
                    OR current_setting('belbur.identity_executor', true) IS DISTINCT FROM 'customer-identity-execution-v1'
                    OR NEW.run_id IS NULL OR NEW.approval_id IS NULL THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;

                SELECT approval.approved_at, approval.expires_at
                INTO approval_starts_at, approval_ends_at
                FROM customer_import_run_items AS item
                JOIN customer_import_runs AS run ON run.id = item.run_id
                JOIN customer_identity_approvals AS approval ON approval.id = NEW.approval_id AND approval.run_id = run.id
                JOIN users AS approver ON approver.id = approval.approved_by
                JOIN users AS actor ON actor.id = NEW.created_by
                JOIN customers AS customer ON customer.id = NEW.customer_id
                WHERE item.id = NEW.run_item_id AND item.run_id = NEW.run_id
                    AND item.identity_readiness = 'READY'
                    AND NEW.legacy_customer_id = item.legacy_customer_id
                    AND NEW.operation_key = item.operation_key
                    AND NEW.identity_fingerprint = item.identity_fingerprint
                    AND NEW.payload_hash = item.payload_hash
                    AND NEW.source_system = run.source_system
                    AND run.policy_version = 'customer-identity-v1'
                    AND approval.execution_policy_version = 'customer-identity-execution-v1'
                    AND approval.plan_hash = run.plan_hash AND approval.acknowledged = true
                    AND approver.active = true AND approver.role = 'ADMIN'
                    AND actor.active = true AND actor.role = 'ADMIN'
                    AND customer.migration_hold = true
                    AND customer.legacy_customer_id = item.legacy_customer_id
                    AND customer.status = run.proposed_customer_status
                FOR SHARE OF approver, actor, customer;

                -- Check wall-clock expiry after locks, not the transaction start time.
                IF NOT FOUND OR approval_starts_at > clock_timestamp() OR approval_ends_at <= clock_timestamp() THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_identity_bindings_execution_proof BEFORE INSERT ON customer_identity_bindings
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_identity_binding_execution_proof();

            CREATE OR REPLACE FUNCTION enforce_customer_identity_outcome_execution_proof() RETURNS trigger AS $$
            DECLARE
                approval_starts_at timestamptz;
                approval_ends_at timestamptz;
            BEGIN
                IF current_database() IS DISTINCT FROM 'belbur_aqua_test'
                    OR current_setting('belbur.identity_executor', true) IS DISTINCT FROM 'customer-identity-execution-v1' THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;

                SELECT approval.approved_at, approval.expires_at
                INTO approval_starts_at, approval_ends_at
                FROM customer_identity_approvals AS approval
                JOIN customer_import_runs AS run ON run.id = approval.run_id
                JOIN customer_import_run_items AS item ON item.run_id = run.id AND item.id = NEW.run_item_id
                JOIN users AS approver ON approver.id = approval.approved_by
                JOIN users AS actor ON actor.id = NEW.actor_id
                WHERE approval.id = NEW.approval_id AND run.id = NEW.run_id
                    AND approval.plan_hash = run.plan_hash AND approval.acknowledged = true
                    AND approval.execution_policy_version = 'customer-identity-execution-v1'
                    AND approver.active = true AND approver.role = 'ADMIN'
                    AND actor.active = true AND actor.role = 'ADMIN'
                FOR SHARE OF approver, actor;
                IF NOT FOUND OR approval_starts_at > clock_timestamp() OR approval_ends_at <= clock_timestamp() THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('CREATED', 'IDENTICAL_RETRY') THEN
                    SELECT approval.approved_at, approval.expires_at
                    INTO approval_starts_at, approval_ends_at
                    FROM customer_import_run_items AS item
                    JOIN customer_import_runs AS run ON run.id = item.run_id
                    JOIN customer_identity_approvals AS approval ON approval.id = NEW.approval_id AND approval.run_id = run.id
                    JOIN users AS approver ON approver.id = approval.approved_by
                    JOIN users AS actor ON actor.id = NEW.actor_id
                    JOIN customer_identity_bindings AS binding ON binding.id = NEW.binding_id AND binding.customer_id = NEW.customer_id
                    JOIN customers AS customer ON customer.id = binding.customer_id
                    WHERE item.id = NEW.run_item_id AND item.run_id = NEW.run_id
                        AND (item.identity_readiness = 'READY' OR (NEW.outcome = 'IDENTICAL_RETRY' AND item.identity_readiness = 'REVIEW_REQUIRED'))
                        AND binding.source_system = run.source_system
                        AND binding.legacy_customer_id = item.legacy_customer_id
                        AND binding.operation_key = item.operation_key
                        AND binding.identity_fingerprint = item.identity_fingerprint
                        AND binding.payload_hash = item.payload_hash
                        AND run.policy_version = 'customer-identity-v1'
                        AND approval.execution_policy_version = 'customer-identity-execution-v1'
                        AND approval.plan_hash = run.plan_hash AND approval.acknowledged = true
                        AND approver.active = true AND approver.role = 'ADMIN'
                        AND actor.active = true AND actor.role = 'ADMIN'
                        AND customer.migration_hold = true
                        AND customer.legacy_customer_id = item.legacy_customer_id
                        AND customer.status = run.proposed_customer_status
                        -- An identical retry may use immutable provenance from another plan.
                        AND (NEW.outcome = 'IDENTICAL_RETRY' OR (
                            binding.run_item_id = NEW.run_item_id
                            AND binding.run_id = NEW.run_id
                            AND binding.approval_id = NEW.approval_id
                        ))
                    FOR SHARE OF approver, actor, customer;

                    IF NOT FOUND OR approval_starts_at > clock_timestamp() OR approval_ends_at <= clock_timestamp() THEN
                        RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_identity_outcomes_execution_proof BEFORE INSERT ON customer_identity_outcomes
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_identity_outcome_execution_proof();
            SQL);

        foreach (['customer_identity_approvals', 'customer_identity_outcomes'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
        }

        // Remove the old blanket ban only after its fail-closed replacement is installed.
        DB::statement('ALTER TABLE customer_identity_bindings DROP CONSTRAINT customer_identity_bindings_not_enabled');
    }

    public function down(): void
    {
        // Everything this migration created was dropped by 2026_11_14_000002_drop_retired_customer_import_tables.
        if (! Schema::hasTable('customer_identity_bindings')) {
            return;
        }

        // Laravel's PostgreSQL migration transaction holds these locks through rollback DDL.
        DB::statement('LOCK TABLE customer_identity_bindings, customer_identity_outcomes, customer_identity_approvals IN ACCESS EXCLUSIVE MODE');
        foreach (['customer_identity_approvals', 'customer_identity_outcomes', 'customer_identity_bindings'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Identity execution evidence exists. Use a reviewed forward migration or backup plan.');
            }
        }

        // Reinstate A.1's blanket ban before removing any proof or ownership constraint.
        DB::statement('ALTER TABLE customer_identity_bindings ADD CONSTRAINT customer_identity_bindings_not_enabled CHECK (false)');
        Schema::dropIfExists('customer_identity_outcomes');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_identity_outcome_execution_proof()');
        DB::statement('DROP TRIGGER IF EXISTS customer_identity_bindings_execution_proof ON customer_identity_bindings');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_identity_binding_execution_proof()');
        Schema::table('customer_identity_bindings', function (Blueprint $table) {
            $table->dropForeign('customer_identity_bindings_item_run_foreign');
            $table->dropForeign('customer_identity_bindings_approval_run_foreign');
        });
        DB::statement('ALTER TABLE customer_identity_bindings DROP CONSTRAINT customer_identity_bindings_execution_proof_required');
        Schema::table('customer_identity_bindings', function (Blueprint $table) {
            $table->dropColumn(['run_id', 'approval_id']);
        });
        Schema::dropIfExists('customer_identity_approvals');
        Schema::table('customer_import_run_items', function (Blueprint $table) {
            $table->dropUnique('customer_import_run_items_identity_id_run_unique');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_service_import_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('run_id');
            $table->uuid('batch_id');
            $table->char('plan_hash', 64)->unique();
            $table->jsonb('planned_payload');
            $table->foreignId('planned_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('planned_at');
            $table->timestamps();
            $table->foreign(['run_id', 'batch_id'])->references(['id', 'batch_id'])->on('customer_import_runs')->restrictOnDelete();
            $table->unique(['id', 'run_id']);
            $table->index(['batch_id', 'planned_at', 'id']);
        });
        Schema::create('customer_service_import_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('plan_id');
            $table->uuid('run_id');
            $table->unsignedBigInteger('run_item_id');
            $table->jsonb('planned_payload');
            $table->char('payload_hash', 64);
            $table->timestamps();
            $table->foreign(['plan_id', 'run_id'])->references(['id', 'run_id'])->on('customer_service_import_plans')->restrictOnDelete();
            $table->foreign(['run_item_id', 'run_id'])->references(['id', 'run_id'])->on('customer_import_run_items')->restrictOnDelete();
            $table->unique(['plan_id', 'run_item_id']);
            $table->unique(['id', 'plan_id']);
            $table->index(['plan_id', 'id']);
        });
        Schema::create('customer_service_import_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plan_id');
            $table->char('plan_hash', 64);
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->boolean('acknowledged')->default(false);
            $table->timestampTz('approved_at');
            $table->timestampTz('expires_at');
            $table->timestamps();
            $table->foreign('plan_id')->references('id')->on('customer_service_import_plans')->restrictOnDelete();
            $table->unique(['id', 'plan_id']);
            $table->index(['plan_id', 'expires_at']);
        });
        Schema::create('customer_service_import_outcomes', function (Blueprint $table) {
            $table->id();
            $table->uuid('approval_id');
            $table->uuid('plan_id');
            $table->unsignedBigInteger('item_id');
            $table->string('status', 20);
            $table->foreignId('connection_id')->nullable()->constrained('connections')->restrictOnDelete();
            $table->foreignId('meter_id')->nullable()->constrained('meters')->restrictOnDelete();
            $table->foreignId('installation_id')->nullable()->constrained('meter_installations')->restrictOnDelete();
            $table->jsonb('status_event_ids')->default(DB::raw("'[]'::jsonb"));
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('code', 64);
            $table->timestampTz('recorded_at');
            $table->timestamps();
            $table->foreign(['approval_id', 'plan_id'])->references(['id', 'plan_id'])->on('customer_service_import_approvals')->restrictOnDelete();
            $table->foreign(['item_id', 'plan_id'])->references(['id', 'plan_id'])->on('customer_service_import_items')->restrictOnDelete();
            $table->unique(['approval_id', 'item_id']);
            $table->index(['plan_id', 'recorded_at']);
        });

        Schema::create('customer_service_import_reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('approval_id');
            $table->uuid('plan_id');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20);
            $table->jsonb('report');
            $table->char('report_hash', 64);
            $table->timestampTz('recorded_at');
            $table->timestamps();
            $table->foreign(['approval_id', 'plan_id'])->references(['id', 'plan_id'])->on('customer_service_import_approvals')->restrictOnDelete();
            $table->index(['plan_id', 'recorded_at']);
        });

        DB::statement("ALTER TABLE customer_service_import_plans ADD CONSTRAINT customer_service_import_plans_hash CHECK (plan_hash ~ '^[a-f0-9]{64}$'), ADD CONSTRAINT customer_service_import_plans_payload CHECK (jsonb_typeof(planned_payload) = 'object')");
        DB::statement("ALTER TABLE customer_service_import_items ADD CONSTRAINT customer_service_import_items_hash CHECK (payload_hash ~ '^[a-f0-9]{64}$'), ADD CONSTRAINT customer_service_import_items_payload CHECK (jsonb_typeof(planned_payload) = 'object')");
        DB::statement("ALTER TABLE customer_service_import_approvals ADD CONSTRAINT customer_service_import_approvals_hash CHECK (plan_hash ~ '^[a-f0-9]{64}$'), ADD CONSTRAINT customer_service_import_approvals_expiry CHECK (expires_at > approved_at), ADD CONSTRAINT customer_service_import_approvals_acknowledged CHECK (acknowledged = true)");
        DB::statement("ALTER TABLE customer_service_import_outcomes ADD CONSTRAINT customer_service_import_outcomes_status CHECK (status IN ('CREATED', 'IDENTICAL_RETRY', 'CONFLICT', 'SKIPPED')), ADD CONSTRAINT customer_service_import_outcomes_links CHECK ((status IN ('CREATED', 'IDENTICAL_RETRY') AND connection_id IS NOT NULL AND meter_id IS NOT NULL AND installation_id IS NOT NULL) OR (status IN ('CONFLICT', 'SKIPPED') AND connection_id IS NULL AND meter_id IS NULL AND installation_id IS NULL)), ADD CONSTRAINT customer_service_import_outcomes_event_ids CHECK (jsonb_typeof(status_event_ids) = 'array')");
        DB::statement("ALTER TABLE customer_service_import_reconciliations ADD CONSTRAINT customer_service_import_reconciliations_status CHECK (status IN ('PASSED', 'FAILED', 'INCOMPLETE')), ADD CONSTRAINT customer_service_import_reconciliations_report CHECK (jsonb_typeof(report) = 'object'), ADD CONSTRAINT customer_service_import_reconciliations_hash CHECK (report_hash ~ '^[a-f0-9]{64}$')");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_approval() RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM customer_service_import_plans p
                    WHERE p.id = NEW.plan_id AND p.plan_hash = NEW.plan_hash
                ) THEN
                    RAISE EXCEPTION 'Service import approval must match the exact plan hash.' USING ERRCODE = '23514';
                END IF;
                IF NEW.acknowledged IS DISTINCT FROM true OR NEW.approved_at > clock_timestamp()
                    OR NEW.expires_at <= clock_timestamp()
                    OR NEW.expires_at > NEW.approved_at + interval '60 minutes' THEN
                    RAISE EXCEPTION 'Service import approval interval is invalid or expired.' USING ERRCODE = '23514';
                END IF;
                IF NOT EXISTS (SELECT 1 FROM users u WHERE u.id = NEW.approved_by AND u.role = 'ADMIN' AND u.active = true) THEN
                    RAISE EXCEPTION 'Service import approval requires an active administrator.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION prevent_customer_service_import_mutation() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Service import evidence is append-only.' USING ERRCODE = '55000';
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION customer_service_import_context_valid(target_customer bigint) RETURNS boolean AS $$
            DECLARE
                plan_key uuid;
                item_key bigint;
                approval_key uuid;
                actor_key bigint;
                valid_context boolean;
            BEGIN
                IF current_database() NOT IN ('belbur_aqua_dev', 'belbur_aqua_test')
                    OR current_setting('belbur.customer_service_executor', true) IS DISTINCT FROM 'customer-service-execution-v1' THEN
                    RETURN false;
                END IF;
                BEGIN
                    plan_key := nullif(current_setting('belbur.customer_service_plan_id', true), '')::uuid;
                    item_key := nullif(current_setting('belbur.customer_service_item_id', true), '')::bigint;
                    approval_key := nullif(current_setting('belbur.customer_service_approval_id', true), '')::uuid;
                    actor_key := nullif(current_setting('belbur.customer_service_actor_id', true), '')::bigint;
                EXCEPTION WHEN invalid_text_representation THEN
                    RETURN false;
                END;
                SELECT true INTO valid_context
                FROM customer_service_import_plans AS plan
                JOIN customer_service_import_items AS item ON item.plan_id = plan.id AND item.id = item_key
                JOIN customer_service_import_approvals AS approval ON approval.plan_id = plan.id AND approval.id = approval_key
                JOIN customer_import_runs AS identity_run ON identity_run.id = item.run_id
                JOIN customer_import_run_items AS identity_item ON identity_item.id = item.run_item_id AND identity_item.run_id = item.run_id
                JOIN customer_identity_bindings AS binding ON binding.id = (item.planned_payload->>'binding_id')::uuid
                    AND binding.source_system = identity_run.source_system
                    AND binding.legacy_customer_id = identity_item.legacy_customer_id
                    AND binding.identity_fingerprint = identity_item.identity_fingerprint
                JOIN customers AS customer ON customer.id = binding.customer_id
                JOIN users AS approver ON approver.id = approval.approved_by
                JOIN users AS actor ON actor.id = actor_key
                WHERE plan.id = plan_key AND plan.planned_payload->>'policy_version' = 'customer-service-readiness-v1'
                    AND plan.planned_payload->>'source_checksum' = identity_run.source_checksum
                    AND approval.plan_hash = plan.plan_hash
                    AND approval.acknowledged = true AND approval.approved_at <= clock_timestamp()
                    AND approval.expires_at > clock_timestamp()
                    AND approver.active = true AND approver.role = 'ADMIN'
                    AND actor.active = true AND actor.role = 'ADMIN'
                    AND customer.id = target_customer AND customer.migration_hold = true
                    AND item.planned_payload->>'readiness' = 'READY'
                    AND (item.planned_payload->>'customer_id')::bigint = customer.id
                FOR SHARE OF approval, approver, actor, customer;
                RETURN coalesce(valid_context, false);
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_connection() RETURNS trigger AS $$
            DECLARE held boolean;
            BEGIN
                SELECT migration_hold INTO held FROM customers WHERE id = NEW.customer_id;
                IF coalesce(held, false) AND NOT customer_service_import_context_valid(NEW.customer_id) THEN
                    RAISE EXCEPTION 'Held customer service writes require an approved service import.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_installation() RETURNS trigger AS $$
            DECLARE
                target_customer bigint;
                held boolean;
            BEGIN
                SELECT customer_id INTO target_customer FROM connections WHERE id = NEW.connection_id;
                SELECT migration_hold INTO held FROM customers WHERE id = target_customer;
                IF coalesce(held, false) AND NOT customer_service_import_context_valid(target_customer) THEN
                    RAISE EXCEPTION 'Held customer meter installations require an approved service import.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_status_event() RETURNS trigger AS $$
            DECLARE
                target_customer bigint;
                held boolean;
                valid_held_disconnection boolean := false;
            BEGIN
                SELECT customer_id INTO target_customer FROM connections WHERE id = NEW.connection_id;
                SELECT migration_hold INTO held FROM customers WHERE id = target_customer;
                IF coalesce(held, false) AND NEW.event_type = 'DISCONNECTION' AND NEW.reconnection_fee IS NULL
                    AND current_setting('belbur.held_customer_disconnect_connection_id', true) = NEW.connection_id::text
                    AND current_setting('belbur.held_customer_disconnect_actor_id', true) = NEW.created_by::text THEN
                    SELECT EXISTS (
                        SELECT 1 FROM connections connection
                        JOIN users actor ON actor.id = NEW.created_by
                        WHERE connection.id = NEW.connection_id AND connection.customer_id = target_customer
                            AND connection.status = 'DISCONNECTED' AND actor.active = true AND actor.role = 'ADMIN'
                    ) INTO valid_held_disconnection;
                END IF;
                IF coalesce(held, false) AND NOT customer_service_import_context_valid(target_customer)
                    AND NOT valid_held_disconnection THEN
                    RAISE EXCEPTION 'Held customer status history requires an approved import or validated nonfinancial disconnection.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_outcome() RETURNS trigger AS $$
            DECLARE
                expected_customer bigint;
                payload jsonb;
                event_count integer;
                matching_events integer;
            BEGIN
                SELECT (item.planned_payload->>'customer_id')::bigint, item.planned_payload->'payload'
                INTO expected_customer, payload
                FROM customer_service_import_items AS item
                JOIN customer_service_import_plans AS plan ON plan.id = item.plan_id
                JOIN customer_service_import_approvals AS approval ON approval.id = NEW.approval_id AND approval.plan_id = plan.id
                JOIN users AS actor ON actor.id = NEW.actor_id
                WHERE item.id = NEW.item_id AND item.plan_id = NEW.plan_id
                    AND plan.plan_hash = approval.plan_hash
                    AND approval.acknowledged = true
                    AND approval.approved_at <= clock_timestamp() AND approval.expires_at > clock_timestamp()
                    AND actor.active = true AND actor.role = 'ADMIN'
                FOR SHARE OF approval, actor;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Service import outcome does not have a current approved plan and administrator.' USING ERRCODE = '23514';
                END IF;
                IF NEW.status IN ('CREATED', 'IDENTICAL_RETRY') THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM connections c
                        JOIN meter_installations installation ON installation.id = NEW.installation_id
                            AND installation.connection_id = c.id AND installation.meter_id = NEW.meter_id
                        JOIN meters meter ON meter.id = NEW.meter_id
                        WHERE c.id = NEW.connection_id AND c.customer_id = expected_customer
                            AND c.connected_at = (payload->>'connection_date')::date
                            AND c.status = payload->>'connection_status'
                            AND c.zone IS NOT DISTINCT FROM payload->>'zone'
                            AND c.address IS NOT DISTINCT FROM payload->>'address'
                            AND meter.meter_number = payload->>'meter_number'
                            AND meter.status = 'INSTALLED'
                            AND installation.installed_at = (payload->>'connection_date')::date
                            AND installation.initial_reading = (payload->>'initial_reading')::numeric
                    ) THEN
                        RAISE EXCEPTION 'Service import outcome does not match the installed connection and meter.' USING ERRCODE = '23514';
                    END IF;
                    SELECT jsonb_array_length(NEW.status_event_ids) INTO event_count;
                    SELECT count(*) INTO matching_events
                    FROM jsonb_array_elements_text(NEW.status_event_ids) AS event_id(value)
                    JOIN connection_status_events event ON event.id = event_id.value::bigint AND event.connection_id = NEW.connection_id;
                    IF matching_events <> event_count THEN
                        RAISE EXCEPTION 'Service import status-event audit references do not match the connection.' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_service_import_approvals_validate BEFORE INSERT ON customer_service_import_approvals
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_approval();
            CREATE OR REPLACE FUNCTION enforce_customer_service_import_reconciliation() RETURNS trigger AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM customer_service_import_approvals AS approval
                    JOIN customer_service_import_plans AS plan ON plan.id = approval.plan_id
                    JOIN users AS actor ON actor.id = NEW.actor_id
                    WHERE approval.id = NEW.approval_id AND approval.plan_id = NEW.plan_id
                        AND approval.plan_hash = plan.plan_hash AND approval.acknowledged = true
                        AND actor.active = true AND actor.role = 'ADMIN'
                ) THEN
                    RAISE EXCEPTION 'Service import reconciliation requires its approved plan and an active administrator.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_service_import_outcomes_validate BEFORE INSERT ON customer_service_import_outcomes
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_outcome();
            CREATE TRIGGER customer_service_import_reconciliations_validate BEFORE INSERT ON customer_service_import_reconciliations
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_reconciliation();
            CREATE TRIGGER customer_service_import_connections_guard BEFORE INSERT ON connections
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_connection();
            CREATE TRIGGER customer_service_import_installations_guard BEFORE INSERT ON meter_installations
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_installation();
            CREATE TRIGGER customer_service_import_status_events_guard BEFORE INSERT ON connection_status_events
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_service_import_status_event();
            SQL);
        foreach (['customer_service_import_plans', 'customer_service_import_items', 'customer_service_import_approvals', 'customer_service_import_outcomes', 'customer_service_import_reconciliations'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION prevent_customer_service_import_mutation()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION prevent_customer_service_import_mutation()");
        }
    }

    public function down(): void
    {
        foreach (['customer_service_import_reconciliations', 'customer_service_import_outcomes', 'customer_service_import_approvals', 'customer_service_import_items', 'customer_service_import_plans'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Service import evidence exists; removal requires a reviewed forward migration.');
            }
        }
        DB::statement('DROP TRIGGER IF EXISTS customer_service_import_connections_guard ON connections');
        DB::statement('DROP TRIGGER IF EXISTS customer_service_import_installations_guard ON meter_installations');
        DB::statement('DROP TRIGGER IF EXISTS customer_service_import_status_events_guard ON connection_status_events');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_status_event()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_installation()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_connection()');
        DB::statement('DROP FUNCTION IF EXISTS customer_service_import_context_valid(bigint)');
        Schema::dropIfExists('customer_service_import_reconciliations');
        Schema::dropIfExists('customer_service_import_outcomes');
        Schema::dropIfExists('customer_service_import_approvals');
        Schema::dropIfExists('customer_service_import_items');
        Schema::dropIfExists('customer_service_import_plans');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_reconciliation()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_outcome()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_customer_service_import_approval()');
        DB::statement('DROP FUNCTION IF EXISTS prevent_customer_service_import_mutation()');
    }
};

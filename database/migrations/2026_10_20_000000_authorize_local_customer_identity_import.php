<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing immutable receipts remain untouched; only new local receipts require a number.
        Schema::table('customer_identity_bindings', function (Blueprint $table) {
            $table->string('customer_number', 30)->nullable();
        });
        $this->createEvidenceValidators();

        Schema::create('customer_identity_local_authorizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->string('environment', 20)->default('local');
            $table->string('database_name')->default('belbur_aqua_dev');
            $table->string('database_oid', 30);
            $table->string('server_address', 45);
            $table->integer('server_port');
            $table->boolean('enabled')->default(false);
            $table->string('backup_manifest')->nullable();
            $table->char('backup_sha256', 64)->nullable();
            $table->char('verification_hash', 64)->nullable();
            $table->char('source_checksum', 64)->nullable();
            $table->char('pilot_selection_hash', 64)->nullable();
            $table->timestampTz('issued_at');
            $table->timestampTz('expires_at');
            $table->timestamps();
            $table->index(['issued_at', 'id']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE customer_identity_local_authorizations
                ADD CONSTRAINT customer_identity_local_authorizations_context CHECK (
                    environment = 'local' AND database_name = 'belbur_aqua_dev'
                    AND server_address IN ('127.0.0.1', '::1')
                    AND server_port BETWEEN 1 AND 65535
                ),
                ADD CONSTRAINT customer_identity_local_authorizations_database_oid CHECK (
                    CASE WHEN database_oid ~ '^[1-9][0-9]{0,9}$'
                        THEN database_oid::bigint BETWEEN 1 AND 4294967295
                        ELSE false
                    END
                ),
                ADD CONSTRAINT customer_identity_local_authorizations_manifest_leaf CHECK (
                    backup_manifest IS NULL OR (
                        backup_manifest NOT IN ('', '.', '..')
                        AND position('/' IN backup_manifest) = 0
                        AND position(chr(92) IN backup_manifest) = 0
                        AND backup_manifest !~ '[[:cntrl:]]'
                    )
                ),
                ADD CONSTRAINT customer_identity_local_authorizations_enabled_evidence CHECK (
                    NOT enabled OR (
                        backup_manifest IS NOT NULL AND backup_sha256 IS NOT NULL
                        AND verification_hash IS NOT NULL AND source_checksum IS NOT NULL
                        AND pilot_selection_hash IS NOT NULL
                    )
                ),
                ADD CONSTRAINT customer_identity_local_authorizations_expiry CHECK (
                    expires_at > issued_at AND expires_at <= issued_at + interval '24 hours'
                );
            SQL);
        foreach (['backup_sha256', 'verification_hash', 'source_checksum', 'pilot_selection_hash'] as $column) {
            DB::statement("ALTER TABLE customer_identity_local_authorizations ADD CONSTRAINT customer_identity_local_authorizations_{$column}_hex CHECK ({$column} ~ '^[a-f0-9]{64}$')");
        }

        Schema::create('customer_identity_permits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('approval_id')->unique()->constrained('customer_identity_approvals')->restrictOnDelete();
            $table->foreignUuid('authorization_id')->constrained('customer_identity_local_authorizations')->restrictOnDelete();
            $table->enum('purpose', ['PILOT', 'REMAINDER']);
            $table->jsonb('item_ids');
            $table->char('selection_hash', 64);
            $table->text('baseline');
            $table->char('baseline_hash', 64);
            $table->uuid('pilot_reconciliation_id')->nullable();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at');
            $table->timestampTz('expires_at');
            $table->timestamps();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE customer_identity_permits
                ADD CONSTRAINT customer_identity_permits_items CHECK (
                    CASE WHEN customer_identity_item_ids_valid(item_ids) THEN
                        (purpose = 'PILOT' AND jsonb_array_length(item_ids) = 5)
                            OR (purpose = 'REMAINDER' AND jsonb_array_length(item_ids) BETWEEN 1 AND 5000)
                    ELSE false END
                ),
                ADD CONSTRAINT customer_identity_permits_pilot_reference CHECK (
                    (purpose = 'PILOT' AND pilot_reconciliation_id IS NULL)
                    OR (purpose = 'REMAINDER' AND pilot_reconciliation_id IS NOT NULL)
                ),
                ADD CONSTRAINT customer_identity_permits_expiry CHECK (expires_at > approved_at),
                ADD CONSTRAINT customer_identity_permits_baseline_present CHECK (length(baseline) > 0);
            SQL);
        foreach (['selection_hash', 'baseline_hash'] as $column) {
            DB::statement("ALTER TABLE customer_identity_permits ADD CONSTRAINT customer_identity_permits_{$column}_hex CHECK ({$column} ~ '^[a-f0-9]{64}$')");
        }

        Schema::create('customer_identity_reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('permit_id')->constrained('customer_identity_permits')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['PASSED', 'FAILED', 'INCOMPLETE']);
            $table->jsonb('report');
            $table->char('report_hash', 64);
            $table->timestampTz('recorded_at');
            $table->timestamps();
            $table->index(['permit_id', 'recorded_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE customer_identity_reconciliations
                ADD CONSTRAINT customer_identity_reconciliations_report CHECK (
                    customer_identity_report_valid(report)
                ),
                ADD CONSTRAINT customer_identity_reconciliations_report_hash_hex CHECK (report_hash ~ '^[a-f0-9]{64}$');
            SQL);
        Schema::table('customer_identity_permits', function (Blueprint $table) {
            $table->foreign('pilot_reconciliation_id')->references('id')->on('customer_identity_reconciliations')->restrictOnDelete();
        });

        foreach (['customer_identity_local_authorizations', 'customer_identity_permits', 'customer_identity_reconciliations'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION prevent_customer_identity_plan_mutation()");
        }

        $this->createEvidenceProofs();

        // This is only a database backstop. No authorization is issued by this migration.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION customer_identity_execution_context_allowed(
                requested_approval_id uuid, requested_item_id bigint, requested_actor_id bigint
            ) RETURNS boolean AS $$
            DECLARE
                permit_setting text;
                authorization_starts_at timestamptz;
                authorization_ends_at timestamptz;
                permit_starts_at timestamptz;
                permit_ends_at timestamptz;
            BEGIN
                IF current_setting('belbur.identity_executor', true) IS DISTINCT FROM 'customer-identity-execution-v1' THEN
                    RETURN false;
                END IF;
                -- Ordinary A.2 synthetic callers retain their original API. Tests that explicitly
                -- request local context exercise the same evidence proofs, on the test database only.
                IF current_database() = 'belbur_aqua_test'
                    AND current_setting('belbur.identity_environment', true) IS DISTINCT FROM 'local' THEN
                    RETURN true;
                END IF;
                IF current_database() NOT IN ('belbur_aqua_dev', 'belbur_aqua_test')
                    OR current_setting('belbur.identity_environment', true) IS DISTINCT FROM 'local' THEN
                    RETURN false;
                END IF;
                permit_setting := current_setting('belbur.identity_permit_id', true);
                IF permit_setting IS NULL OR permit_setting !~* '^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$' THEN
                    RETURN false;
                END IF;

                -- Hold the five pilot targets stable while authorizing a remainder item.
                PERFORM customer.id FROM customer_identity_permits AS requested
                JOIN customer_identity_reconciliations AS receipt ON receipt.id = requested.pilot_reconciliation_id
                JOIN customer_identity_permits AS pilot ON pilot.id = receipt.permit_id
                JOIN customer_identity_bindings AS binding ON binding.approval_id = pilot.approval_id
                JOIN customers AS customer ON customer.id = binding.customer_id
                WHERE requested.id = permit_setting::uuid AND requested.purpose = 'REMAINDER'
                ORDER BY customer.id FOR SHARE OF customer;

                SELECT local_authorization.issued_at, local_authorization.expires_at, permit.approved_at, permit.expires_at
                INTO authorization_starts_at, authorization_ends_at, permit_starts_at, permit_ends_at
                FROM (
                    -- Never filter out revocations, expired grants or future grants before choosing the latest row.
                    SELECT * FROM customer_identity_local_authorizations
                    ORDER BY issued_at DESC, id DESC LIMIT 1
                ) AS local_authorization
                JOIN pg_catalog.pg_database AS current_db ON current_db.datname = current_database()
                JOIN customer_identity_permits AS permit ON permit.id = permit_setting::uuid
                    AND permit.authorization_id = local_authorization.id AND permit.approval_id = requested_approval_id
                JOIN customer_identity_approvals AS approval ON approval.id = permit.approval_id
                JOIN customer_import_runs AS run ON run.id = approval.run_id
                JOIN customer_import_run_items AS item ON item.id = requested_item_id AND item.run_id = run.id
                JOIN users AS authorizer ON authorizer.id = local_authorization.authorized_by
                JOIN users AS permit_approver ON permit_approver.id = permit.approved_by
                JOIN users AS actor ON actor.id = requested_actor_id
                WHERE local_authorization.enabled = true
                    AND local_authorization.environment = 'local' AND local_authorization.database_name = 'belbur_aqua_dev'
                    AND local_authorization.database_oid = current_db.oid::text
                    AND local_authorization.server_address = host(inet_server_addr())
                    AND local_authorization.server_port = current_setting('port')::integer
                    AND customer_identity_local_grant_allowed(local_authorization.id, run.source_checksum)
                    AND approval.plan_hash = run.plan_hash AND approval.acknowledged = true
                    AND approval.execution_policy_version = 'customer-identity-execution-v1'
                    AND permit.approved_by = approval.approved_by
                    AND permit.approved_at >= approval.approved_at AND permit.expires_at <= approval.expires_at
                    AND permit.expires_at <= local_authorization.expires_at
                    AND permit.selection_hash = customer_identity_selection_hash(run.plan_hash, permit.purpose, permit.item_ids, permit.pilot_reconciliation_id)
                    AND permit.item_ids @> jsonb_build_array(requested_item_id)
                    AND authorizer.active = true AND authorizer.role = 'ADMIN'
                    AND permit_approver.active = true AND permit_approver.role = 'ADMIN'
                    AND actor.active = true AND actor.role = 'ADMIN'
                    AND NOT customer_identity_source_failed(run.source_system, run.source_checksum)
                    AND NOT EXISTS (
                        SELECT 1 FROM customer_identity_outcomes AS failed
                        WHERE failed.approval_id = approval.id AND failed.outcome IN ('CONFLICT', 'SKIPPED')
                    )
                    AND (
                        (permit.purpose = 'PILOT' AND permit.selection_hash = local_authorization.pilot_selection_hash)
                        OR (permit.purpose = 'REMAINDER' AND customer_identity_passed_pilot(
                            permit.pilot_reconciliation_id, run.id, local_authorization.pilot_selection_hash
                        ))
                    )
                FOR SHARE OF authorizer, permit_approver, actor;

                -- Recheck wall-clock lifetimes after fresh administrator locks have been acquired.
                IF NOT FOUND OR authorization_starts_at > clock_timestamp() OR authorization_ends_at <= clock_timestamp()
                    OR permit_starts_at > clock_timestamp() OR permit_ends_at <= clock_timestamp() THEN
                    RETURN false;
                END IF;
                RETURN true;
            END;
            $$ LANGUAGE plpgsql;
            SQL);

        // Retain the original A.2 proofs and require the generated number in local context.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION enforce_customer_identity_binding_execution_proof() RETURNS trigger AS $$
            DECLARE
                approval_starts_at timestamptz;
                approval_ends_at timestamptz;
                actual_number text;
            BEGIN
                IF customer_identity_execution_context_allowed(NEW.approval_id, NEW.run_item_id, NEW.created_by) IS DISTINCT FROM true
                    OR NEW.run_id IS NULL OR NEW.approval_id IS NULL THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;
                IF current_database() <> 'belbur_aqua_test'
                    OR current_setting('belbur.identity_environment', true) = 'local' THEN
                    SELECT customer_number INTO actual_number FROM customers WHERE id = NEW.customer_id FOR SHARE;
                    IF NEW.customer_number IS NULL OR NEW.customer_number IS DISTINCT FROM actual_number
                        OR NEW.customer_number !~ '^CUS-[A-Z0-9]{8}$' THEN
                        RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                    END IF;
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

            CREATE OR REPLACE FUNCTION enforce_customer_identity_outcome_execution_proof() RETURNS trigger AS $$
            DECLARE
                approval_starts_at timestamptz;
                approval_ends_at timestamptz;
            BEGIN
                IF customer_identity_execution_context_allowed(NEW.approval_id, NEW.run_item_id, NEW.actor_id) IS DISTINCT FROM true THEN
                    RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                END IF;
                IF NEW.outcome IN ('CREATED', 'IDENTICAL_RETRY') AND (
                    current_database() <> 'belbur_aqua_test'
                    OR current_setting('belbur.identity_environment', true) = 'local'
                ) THEN
                    PERFORM customer.id FROM customer_identity_bindings AS binding
                    JOIN customers AS customer ON customer.id = binding.customer_id
                    WHERE binding.id = NEW.binding_id AND binding.customer_id = NEW.customer_id
                        AND binding.customer_number IS NOT NULL AND binding.customer_number = customer.customer_number
                        AND binding.customer_number ~ '^CUS-[A-Z0-9]{8}$'
                    FOR SHARE OF customer;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Customer identity execution proof is invalid.' USING ERRCODE = '23514';
                    END IF;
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
            SQL);
    }

    private function createEvidenceValidators(): void
    {
        // PostgreSQL functions survive the table-only rebuild used by RefreshDatabase.
        // Replace their definitions in place, preserving OIDs and constraint dependencies.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION customer_identity_item_ids_valid(ids jsonb) RETURNS boolean AS $$
            DECLARE
                item jsonb;
                previous_id bigint := 0;
                item_id bigint;
            BEGIN
                IF jsonb_typeof(ids) IS DISTINCT FROM 'array' THEN RETURN false; END IF;
                IF jsonb_array_length(ids) NOT BETWEEN 1 AND 5000 THEN RETURN false; END IF;
                -- Iterate the actual elements: lax JSONPath filters unwrap arrays before type().
                FOR item IN SELECT value FROM jsonb_array_elements(ids) LOOP
                    IF jsonb_typeof(item) <> 'number' THEN RETURN false; END IF;
                    IF item::text !~ '^[1-9][0-9]*$' OR item::numeric > 9223372036854775807 THEN RETURN false; END IF;
                    item_id := item::text::bigint;
                    IF item_id <= previous_id THEN RETURN false; END IF;
                    previous_id := item_id;
                END LOOP;
                RETURN true;
            END;
            $$ LANGUAGE plpgsql IMMUTABLE;

            CREATE OR REPLACE FUNCTION customer_identity_report_valid(document jsonb) RETURNS boolean AS $$
            DECLARE
                counts jsonb;
                hashes jsonb;
                item jsonb;
                count_keys text[] := ARRAY['source_total', 'selected_total', 'created', 'identical_retry', 'conflict',
                    'skipped', 'pending', 'source_imported', 'source_pending', 'held', 'customer_mismatches',
                    'unexpected_domain_tables', 'unexpected_existing_customers'];
                hash_keys text[] := ARRAY['baseline', 'selection', 'source', 'native_customers_before',
                    'native_customers_after', 'domains_before', 'domains_after', 'source_bindings'];
            BEGIN
                IF jsonb_typeof(document) IS DISTINCT FROM 'object' THEN RETURN false; END IF;
                IF NOT (document ?& ARRAY['counts', 'hashes']) OR document - ARRAY['counts', 'hashes'] <> '{}'::jsonb THEN
                    RETURN false;
                END IF;
                counts := document->'counts';
                hashes := document->'hashes';
                IF jsonb_typeof(counts) IS DISTINCT FROM 'object' OR jsonb_typeof(hashes) IS DISTINCT FROM 'object' THEN
                    RETURN false;
                END IF;
                IF NOT (counts ?& count_keys) OR counts - count_keys <> '{}'::jsonb
                    OR NOT (hashes ?& hash_keys) OR hashes - hash_keys <> '{}'::jsonb THEN RETURN false; END IF;
                FOR item IN SELECT value FROM jsonb_each(counts) LOOP
                    IF jsonb_typeof(item) <> 'number' THEN RETURN false; END IF;
                    IF item::text !~ '^(0|[1-9][0-9]*)$' OR item::numeric > 9223372036854775807 THEN RETURN false; END IF;
                END LOOP;
                FOR item IN SELECT value FROM jsonb_each(hashes) LOOP
                    IF jsonb_typeof(item) <> 'string' THEN RETURN false; END IF;
                    IF (item #>> '{}') !~ '^[a-f0-9]{64}$' THEN RETURN false; END IF;
                END LOOP;
                RETURN true;
            END;
            $$ LANGUAGE plpgsql IMMUTABLE;

            -- These serializers accept only the controlled ASCII keys/hashes, integer IDs/counts,
            -- UUIDs and policy constants used below. Compact separators and C key order match
            -- PHP json_encode(canonical(...)) exactly; jsonb::text alone adds different whitespace.
            CREATE OR REPLACE FUNCTION customer_identity_evidence_json(document jsonb) RETURNS text AS $$
            BEGIN
                IF jsonb_typeof(document) = 'object' THEN
                    RETURN '{' || COALESCE((SELECT string_agg(to_json(entry.key)::text || ':' ||
                        customer_identity_evidence_json(entry.value), ',' ORDER BY entry.key COLLATE "C")
                        FROM jsonb_each(document) AS entry), '') || '}';
                ELSIF jsonb_typeof(document) = 'array' THEN
                    RETURN '[' || COALESCE((SELECT string_agg(customer_identity_evidence_json(entry.value), ',' ORDER BY entry.position)
                        FROM jsonb_array_elements(document) WITH ORDINALITY AS entry(value, position)), '') || ']';
                END IF;
                RETURN document::text;
            END;
            $$ LANGUAGE plpgsql IMMUTABLE STRICT;

            CREATE OR REPLACE FUNCTION customer_identity_evidence_hash(document jsonb) RETURNS text AS $$
                SELECT encode(sha256(convert_to(customer_identity_evidence_json(document), 'UTF8')), 'hex');
            $$ LANGUAGE sql IMMUTABLE STRICT;

            CREATE OR REPLACE FUNCTION customer_identity_selection_hash(plan_hash text, purpose text, ids jsonb, pilot_id uuid) RETURNS text AS $$
                SELECT customer_identity_evidence_hash(jsonb_build_array(
                    'customer-identity-local-import-v1', plan_hash, purpose, ids, pilot_id
                )) WHERE customer_identity_item_ids_valid(ids);
            $$ LANGUAGE sql IMMUTABLE;
            SQL);
    }

    private function createEvidenceProofs(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION customer_identity_source_failed(source_name text, checksum text) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1 FROM customer_identity_reconciliations AS receipt
                    JOIN customer_identity_permits AS permit ON permit.id = receipt.permit_id
                    JOIN customer_identity_approvals AS approval ON approval.id = permit.approval_id
                    JOIN customer_import_runs AS run ON run.id = approval.run_id
                    WHERE run.source_system = source_name AND run.source_checksum = checksum AND receipt.status = 'FAILED'
                );
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION customer_identity_verified_bindings(requested_run_id uuid)
            RETURNS TABLE(item_id bigint, binding_id uuid, customer_id bigint, approval_id uuid) AS $$
                SELECT item.id, binding.id, customer.id, binding.approval_id
                FROM customer_import_runs AS run
                JOIN customer_import_run_items AS item ON item.run_id = run.id
                JOIN customer_identity_bindings AS binding ON binding.source_system = run.source_system
                    AND binding.legacy_customer_id = item.legacy_customer_id AND binding.operation_key = item.operation_key
                    AND binding.identity_fingerprint = item.identity_fingerprint AND binding.payload_hash = item.payload_hash
                JOIN customer_import_run_items AS origin ON origin.id = binding.run_item_id AND origin.run_id = binding.run_id
                    AND origin.legacy_customer_id = binding.legacy_customer_id AND origin.operation_key = binding.operation_key
                    AND origin.identity_fingerprint = binding.identity_fingerprint AND origin.payload_hash = binding.payload_hash
                JOIN customer_import_runs AS origin_run ON origin_run.id = origin.run_id
                    AND origin_run.source_system = run.source_system AND origin_run.source_checksum = run.source_checksum
                    AND origin_run.policy_version = 'customer-identity-v1'
                JOIN customer_identity_approvals AS approval ON approval.id = binding.approval_id AND approval.run_id = origin_run.id
                    AND approval.plan_hash = origin_run.plan_hash AND approval.acknowledged = true
                    AND approval.execution_policy_version = 'customer-identity-execution-v1'
                JOIN customer_identity_permits AS permit ON permit.approval_id = approval.id
                    AND permit.item_ids @> jsonb_build_array(origin.id)
                JOIN customer_identity_outcomes AS creation ON creation.binding_id = binding.id AND creation.customer_id = binding.customer_id
                    AND creation.run_id = origin.run_id AND creation.run_item_id = origin.id AND creation.approval_id = approval.id
                    AND creation.outcome = 'CREATED' AND creation.code = 'CREATED'
                JOIN customers AS customer ON customer.id = binding.customer_id
                    AND customer.legacy_customer_id = item.legacy_customer_id AND customer.status = run.proposed_customer_status
                    AND customer.migration_hold = true AND binding.customer_number IS NOT NULL
                    AND binding.customer_number = customer.customer_number AND binding.customer_number ~ '^CUS-[A-Z0-9]{8}$'
                WHERE run.id = requested_run_id AND origin.identity_readiness = 'READY';
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION customer_identity_pilot_proven(requested_permit_id uuid) RETURNS boolean AS $$
                SELECT COALESCE((SELECT permit.purpose = 'PILOT' AND jsonb_array_length(permit.item_ids) = 5
                    AND NOT customer_identity_source_failed(run.source_system, run.source_checksum)
                    AND (SELECT count(*) FROM customer_identity_outcomes WHERE approval_id = approval.id) = 5
                    AND (SELECT count(*) FROM customer_identity_verified_bindings(run.id) AS verified
                        JOIN customer_identity_outcomes AS outcome ON outcome.approval_id = approval.id AND outcome.run_item_id = verified.item_id
                            AND outcome.binding_id = verified.binding_id AND outcome.customer_id = verified.customer_id
                            AND outcome.run_id = run.id AND outcome.outcome = 'CREATED' AND outcome.code = 'CREATED'
                        WHERE verified.approval_id = approval.id AND permit.item_ids @> jsonb_build_array(verified.item_id)) = 5
                    FROM customer_identity_permits AS permit
                    JOIN customer_identity_approvals AS approval ON approval.id = permit.approval_id
                    JOIN customer_import_runs AS run ON run.id = approval.run_id
                    WHERE permit.id = requested_permit_id), false);
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION customer_identity_passed_pilot(receipt_id uuid, requested_run_id uuid, requested_selection_hash text) RETURNS boolean AS $$
                SELECT COALESCE((SELECT receipt.status = 'PASSED' AND pilot.purpose = 'PILOT'
                    AND pilot.selection_hash = requested_selection_hash AND customer_identity_pilot_proven(pilot.id)
                    AND receipt.report_hash = customer_identity_evidence_hash(receipt.report)
                    AND receipt.report->'hashes'->>'baseline' = pilot.baseline_hash
                    AND receipt.report->'hashes'->>'selection' = pilot.selection_hash
                    AND receipt.report->'hashes'->>'source' = run.source_checksum
                    AND receipt.report->'counts'->'created' = '5'::jsonb
                    AND receipt.report->'counts'->'selected_total' = '5'::jsonb
                    AND receipt.report->'counts'->'held' = '5'::jsonb
                    AND NOT EXISTS (
                        SELECT 1 FROM customer_import_run_items AS item
                        WHERE item.run_id = pilot_run.id AND pilot.item_ids @> jsonb_build_array(item.id)
                            AND NOT EXISTS (SELECT 1 FROM customer_import_run_items AS target
                                WHERE target.run_id = run.id AND target.operation_key = item.operation_key
                                    AND target.legacy_customer_id = item.legacy_customer_id
                                    AND target.identity_fingerprint = item.identity_fingerprint AND target.payload_hash = item.payload_hash)
                    )
                    FROM customer_identity_reconciliations AS receipt
                    JOIN customer_identity_permits AS pilot ON pilot.id = receipt.permit_id
                    JOIN customer_identity_approvals AS pilot_approval ON pilot_approval.id = pilot.approval_id
                    JOIN customer_import_runs AS pilot_run ON pilot_run.id = pilot_approval.run_id
                    JOIN customer_import_runs AS run ON run.id = requested_run_id
                        AND run.source_system = pilot_run.source_system AND run.source_checksum = pilot_run.source_checksum
                    WHERE receipt.id = receipt_id), false);
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION customer_identity_local_grant_allowed(authorization_id uuid, checksum text) RETURNS boolean AS $$
            DECLARE
                starts_at timestamptz;
                ends_at timestamptz;
            BEGIN
                IF current_database() NOT IN ('belbur_aqua_dev', 'belbur_aqua_test') THEN RETURN false; END IF;
                SELECT grant_row.issued_at, grant_row.expires_at INTO starts_at, ends_at
                FROM (SELECT * FROM customer_identity_local_authorizations ORDER BY issued_at DESC, id DESC LIMIT 1) AS grant_row
                JOIN users AS actor ON actor.id = grant_row.authorized_by
                JOIN pg_catalog.pg_database AS current_db ON current_db.datname = current_database()
                WHERE grant_row.id = authorization_id AND grant_row.enabled = true
                    AND grant_row.environment = 'local' AND grant_row.database_name = 'belbur_aqua_dev'
                    AND grant_row.database_oid = current_db.oid::text
                    AND grant_row.server_address = host(inet_server_addr()) AND grant_row.server_address IN ('127.0.0.1', '::1')
                    AND grant_row.server_port = inet_server_port() AND grant_row.source_checksum = checksum
                    AND length(grant_row.backup_manifest) <= 161
                    AND grant_row.backup_manifest ~ '^[A-Za-z0-9][A-Za-z0-9_.-]{0,160}\.manifest\.json$'
                    AND position('..' IN grant_row.backup_manifest) = 0
                    AND actor.active = true AND actor.role = 'ADMIN'
                FOR SHARE OF actor;
                RETURN FOUND AND starts_at <= clock_timestamp() AND ends_at > clock_timestamp()
                    AND ends_at <= starts_at + interval '24 hours';
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION enforce_customer_identity_permit_evidence() RETURNS trigger AS $$
            DECLARE
                evidence record;
                grant_row customer_identity_local_authorizations%ROWTYPE;
                all_ids jsonb;
            BEGIN
                IF NOT customer_identity_item_ids_valid(NEW.item_ids) THEN
                    RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                IF NEW.purpose NOT IN ('PILOT', 'REMAINDER')
                    OR (NEW.purpose = 'PILOT' AND (jsonb_array_length(NEW.item_ids) <> 5 OR NEW.pilot_reconciliation_id IS NOT NULL))
                    OR (NEW.purpose = 'REMAINDER' AND NEW.pilot_reconciliation_id IS NULL)
                    OR NEW.baseline IS NULL OR length(NEW.baseline) = 0 OR NEW.baseline_hash !~ '^[a-f0-9]{64}$' THEN
                    RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                SELECT approval.run_id, approval.approved_by, approval.approved_at AS parent_start, approval.expires_at AS parent_end,
                    run.plan_hash, run.source_system, run.source_checksum
                INTO evidence FROM customer_identity_approvals AS approval
                JOIN customer_import_runs AS run ON run.id = approval.run_id AND run.plan_hash = approval.plan_hash
                JOIN users AS actor ON actor.id = approval.approved_by
                WHERE approval.id = NEW.approval_id AND approval.acknowledged = true
                    AND approval.execution_policy_version = 'customer-identity-execution-v1'
                    AND run.policy_version = 'customer-identity-v1' AND run.source_system = 'belbur-google-customers'
                    AND run.stage = 'IDENTITY' AND run.status = 'PLANNED'
                    AND run.execution_enabled = false AND run.database_checked = true
                    AND actor.active = true AND actor.role = 'ADMIN'
                FOR SHARE OF actor;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                IF NOT customer_identity_local_grant_allowed(NEW.authorization_id, evidence.source_checksum) THEN
                    RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                SELECT * INTO STRICT grant_row FROM customer_identity_local_authorizations WHERE id = NEW.authorization_id;
                SELECT jsonb_agg(id ORDER BY id) INTO all_ids FROM customer_import_run_items WHERE run_id = evidence.run_id;
                IF NEW.approved_by <> evidence.approved_by OR NEW.approved_at < evidence.parent_start
                    OR NEW.approved_at < grant_row.issued_at OR NEW.approved_at > clock_timestamp()
                    OR evidence.parent_start > clock_timestamp() OR evidence.parent_end <= clock_timestamp()
                    OR NEW.expires_at <= clock_timestamp() OR NEW.expires_at <= NEW.approved_at
                    OR NEW.expires_at > evidence.parent_end OR NEW.expires_at > grant_row.expires_at
                    OR NEW.selection_hash IS DISTINCT FROM customer_identity_selection_hash(
                        evidence.plan_hash, NEW.purpose, NEW.item_ids, NEW.pilot_reconciliation_id)
                    OR (SELECT count(*) FROM customer_import_run_items WHERE run_id = evidence.run_id
                        AND NEW.item_ids @> jsonb_build_array(id)) <> jsonb_array_length(NEW.item_ids)
                    OR EXISTS (SELECT 1 FROM customer_identity_outcomes WHERE approval_id = NEW.approval_id)
                    OR customer_identity_source_failed(evidence.source_system, evidence.source_checksum) THEN
                    RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                -- The policy is bound into selection_hash. Baseline ciphertext is deliberately not
                -- decoded here: its contents and baseline_hash must additionally be verified by PHP.
                IF NEW.purpose = 'PILOT' THEN
                    IF NEW.selection_hash <> grant_row.pilot_selection_hash OR EXISTS (
                        SELECT 1 FROM customer_import_run_items AS item
                        WHERE item.run_id = evidence.run_id AND NEW.item_ids @> jsonb_build_array(item.id)
                            AND (item.identity_readiness <> 'READY'
                                OR EXISTS (SELECT 1 FROM customer_identity_bindings AS binding
                                    WHERE binding.operation_key = item.operation_key
                                        OR (binding.source_system = evidence.source_system AND binding.legacy_customer_id = item.legacy_customer_id))
                                OR EXISTS (SELECT 1 FROM customers WHERE legacy_customer_id = item.legacy_customer_id))
                    ) THEN
                        RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                    END IF;
                ELSE
                    PERFORM customer.id FROM customer_identity_reconciliations AS receipt
                    JOIN customer_identity_permits AS pilot ON pilot.id = receipt.permit_id
                    JOIN customer_identity_bindings AS binding ON binding.approval_id = pilot.approval_id
                    JOIN customers AS customer ON customer.id = binding.customer_id
                    WHERE receipt.id = NEW.pilot_reconciliation_id
                    ORDER BY customer.id FOR SHARE OF customer;
                    IF NEW.item_ids IS DISTINCT FROM all_ids OR NOT customer_identity_passed_pilot(
                        NEW.pilot_reconciliation_id, evidence.run_id, grant_row.pilot_selection_hash
                    ) OR EXISTS (
                        SELECT 1 FROM customer_import_run_items AS item
                        WHERE item.run_id = evidence.run_id AND NOT (
                            (item.identity_readiness IN ('READY', 'REVIEW_REQUIRED') AND EXISTS (
                                SELECT 1 FROM customer_identity_verified_bindings(evidence.run_id) AS verified WHERE verified.item_id = item.id))
                            OR (item.identity_readiness = 'READY'
                                AND NOT EXISTS (SELECT 1 FROM customer_identity_bindings AS binding
                                    WHERE binding.operation_key = item.operation_key
                                        OR (binding.source_system = evidence.source_system AND binding.legacy_customer_id = item.legacy_customer_id))
                                AND NOT EXISTS (SELECT 1 FROM customers WHERE legacy_customer_id = item.legacy_customer_id))
                        )
                    ) THEN
                        RAISE EXCEPTION 'Customer identity permit evidence is invalid.' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_identity_permits_insert_proof BEFORE INSERT ON customer_identity_permits
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_identity_permit_evidence();

            CREATE OR REPLACE FUNCTION enforce_customer_identity_reconciliation_evidence() RETURNS trigger AS $$
            DECLARE
                evidence record;
                outcomes record;
                counts jsonb;
                hashes jsonb;
                imported bigint;
                binding_hash text;
            BEGIN
                IF current_database() NOT IN ('belbur_aqua_dev', 'belbur_aqua_test')
                    OR NOT customer_identity_report_valid(NEW.report)
                    OR NEW.report_hash IS DISTINCT FROM customer_identity_evidence_hash(NEW.report) THEN
                    RAISE EXCEPTION 'Customer identity reconciliation evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                SELECT permit.approval_id, permit.purpose, permit.item_ids, permit.baseline_hash, permit.selection_hash,
                    permit.approved_at, approval.run_id, run.source_system, run.source_checksum
                INTO evidence FROM customer_identity_permits AS permit
                JOIN customer_identity_approvals AS approval ON approval.id = permit.approval_id
                JOIN customer_import_runs AS run ON run.id = approval.run_id
                JOIN users AS actor ON actor.id = NEW.actor_id AND actor.active = true AND actor.role = 'ADMIN'
                WHERE permit.id = NEW.permit_id
                FOR SHARE OF actor;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'Customer identity reconciliation evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                counts := NEW.report->'counts';
                hashes := NEW.report->'hashes';
                SELECT count(*) FILTER (WHERE outcome = 'CREATED') AS created,
                    count(*) FILTER (WHERE outcome = 'IDENTICAL_RETRY') AS identical_retry,
                    count(*) FILTER (WHERE outcome = 'CONFLICT') AS conflict,
                    count(*) FILTER (WHERE outcome = 'SKIPPED') AS skipped, count(*) AS total
                INTO outcomes FROM customer_identity_outcomes
                WHERE approval_id = evidence.approval_id AND evidence.item_ids @> jsonb_build_array(run_item_id);
                IF NEW.recorded_at < evidence.approved_at OR NEW.recorded_at > clock_timestamp()
                    OR hashes->>'baseline' <> evidence.baseline_hash OR hashes->>'selection' <> evidence.selection_hash
                    OR hashes->>'source' <> evidence.source_checksum
                    OR counts->'source_total' <> to_jsonb((SELECT count(*) FROM customer_import_run_items WHERE run_id = evidence.run_id))
                    OR counts->'selected_total' <> to_jsonb(jsonb_array_length(evidence.item_ids))
                    OR counts->'created' <> to_jsonb(outcomes.created) OR counts->'identical_retry' <> to_jsonb(outcomes.identical_retry)
                    OR counts->'conflict' <> to_jsonb(outcomes.conflict) OR counts->'skipped' <> to_jsonb(outcomes.skipped)
                    OR counts->'pending' <> to_jsonb(jsonb_array_length(evidence.item_ids) - outcomes.total)
                    OR (counts->>'source_total')::bigint - (counts->>'source_imported')::bigint <> (counts->>'source_pending')::bigint THEN
                    RAISE EXCEPTION 'Customer identity reconciliation evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                IF NEW.status = 'PASSED' THEN
                    PERFORM customer.id FROM customer_import_run_items AS item
                    JOIN customer_identity_bindings AS binding ON binding.operation_key = item.operation_key
                    JOIN customers AS customer ON customer.id = binding.customer_id
                    WHERE item.run_id = evidence.run_id AND evidence.item_ids @> jsonb_build_array(item.id)
                    ORDER BY customer.id FOR SHARE OF customer;
                    SELECT count(*) INTO imported FROM customer_identity_verified_bindings(evidence.run_id);
                    SELECT customer_identity_evidence_hash(COALESCE(jsonb_agg(binding_id ORDER BY binding_id COLLATE "C"), '[]'::jsonb))
                    INTO binding_hash FROM (SELECT DISTINCT binding_id::text AS binding_id
                        FROM customer_identity_verified_bindings(evidence.run_id)) AS bindings;
                    IF outcomes.total <> jsonb_array_length(evidence.item_ids) OR outcomes.conflict <> 0 OR outcomes.skipped <> 0
                        OR counts->'held' <> to_jsonb(jsonb_array_length(evidence.item_ids))
                        OR counts->'source_imported' <> to_jsonb(imported) OR hashes->>'source_bindings' <> binding_hash
                        OR counts->'customer_mismatches' <> '0'::jsonb OR counts->'unexpected_domain_tables' <> '0'::jsonb
                        OR counts->'unexpected_existing_customers' <> '0'::jsonb
                        OR hashes->>'native_customers_before' <> hashes->>'native_customers_after'
                        OR hashes->>'domains_before' <> hashes->>'domains_after'
                        OR customer_identity_source_failed(evidence.source_system, evidence.source_checksum)
                        OR EXISTS (SELECT 1 FROM customer_identity_outcomes WHERE approval_id = evidence.approval_id
                            AND NOT (evidence.item_ids @> jsonb_build_array(run_item_id)))
                        OR (SELECT count(*) FROM customer_identity_verified_bindings(evidence.run_id) AS verified
                            JOIN customer_identity_outcomes AS outcome ON outcome.approval_id = evidence.approval_id
                                AND outcome.run_item_id = verified.item_id AND outcome.binding_id = verified.binding_id
                                AND outcome.customer_id = verified.customer_id AND outcome.run_id = evidence.run_id
                                AND ((outcome.outcome = 'CREATED' AND outcome.code = 'CREATED' AND verified.approval_id = evidence.approval_id)
                                    OR (outcome.outcome = 'IDENTICAL_RETRY' AND outcome.code = 'ALREADY_IMPORTED'))
                            WHERE evidence.item_ids @> jsonb_build_array(verified.item_id)) <> outcomes.total
                        OR EXISTS (SELECT 1 FROM customer_identity_bindings AS binding
                            JOIN customer_identity_outcomes AS outcome ON outcome.binding_id = binding.id
                            WHERE outcome.approval_id = evidence.approval_id AND binding.applied_at > NEW.recorded_at)
                        OR (evidence.purpose = 'PILOT' AND NOT customer_identity_pilot_proven(NEW.permit_id)) THEN
                        RAISE EXCEPTION 'Customer identity reconciliation evidence is invalid.' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.status = 'INCOMPLETE' AND outcomes.total >= jsonb_array_length(evidence.item_ids) THEN
                    RAISE EXCEPTION 'Customer identity reconciliation evidence is invalid.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER customer_identity_reconciliations_insert_proof BEFORE INSERT ON customer_identity_reconciliations
                FOR EACH ROW EXECUTE FUNCTION enforce_customer_identity_reconciliation_evidence();
            SQL);
    }

    public function down(): void
    {
        // Everything this migration created was dropped by 2026_11_14_000002_drop_retired_customer_import_tables.
        if (! Schema::hasTable('customer_identity_bindings')) {
            return;
        }

        // PostgreSQL's migration transaction holds these locks until all rollback DDL is finished.
        DB::statement('LOCK TABLE customer_identity_bindings, customer_identity_outcomes, customer_identity_local_authorizations, customer_identity_permits, customer_identity_reconciliations IN ACCESS EXCLUSIVE MODE');
        foreach (['customer_identity_local_authorizations', 'customer_identity_permits', 'customer_identity_reconciliations'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Local identity authorization evidence exists. Use a reviewed forward migration or backup plan.');
            }
        }
        if (DB::table('customer_identity_bindings')->whereNotNull('customer_number')->exists()) {
            throw new RuntimeException('Customer number evidence exists. Use a reviewed forward migration or backup plan.');
        }

        // Restore the complete original test-only A.2 gates before removing the local helper.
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
            SQL);

        DB::statement('DROP FUNCTION customer_identity_execution_context_allowed(uuid, bigint, bigint)');
        Schema::table('customer_identity_permits', function (Blueprint $table) {
            $table->dropForeign(['pilot_reconciliation_id']);
        });
        Schema::dropIfExists('customer_identity_reconciliations');
        Schema::dropIfExists('customer_identity_permits');
        Schema::dropIfExists('customer_identity_local_authorizations');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION enforce_customer_identity_reconciliation_evidence();
            DROP FUNCTION enforce_customer_identity_permit_evidence();
            DROP FUNCTION customer_identity_passed_pilot(uuid, uuid, text);
            DROP FUNCTION customer_identity_pilot_proven(uuid);
            DROP FUNCTION customer_identity_verified_bindings(uuid);
            DROP FUNCTION customer_identity_source_failed(text, text);
            DROP FUNCTION customer_identity_local_grant_allowed(uuid, text);
            DROP FUNCTION customer_identity_selection_hash(text, text, jsonb, uuid);
            DROP FUNCTION customer_identity_report_valid(jsonb);
            DROP FUNCTION customer_identity_item_ids_valid(jsonb);
            DROP FUNCTION customer_identity_evidence_hash(jsonb);
            DROP FUNCTION customer_identity_evidence_json(jsonb);
            SQL);
        Schema::table('customer_identity_bindings', function (Blueprint $table) {
            $table->dropColumn('customer_number');
        });
    }
};

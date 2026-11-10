<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New-service-fee payments become ordinary receipts: one `payments` row allocated to the fee
 * through `payment_allocations.service_fee_id`, so all money is recorded in one place.
 *
 * Existing `service_fee_payments` rows are copied (with provenance in
 * `payments.legacy_service_fee_payment_id`) and the old table is kept read-only as the
 * rollback source. Amounts, dates, methods, recorders and references are preserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tooLong = DB::table('service_fee_payments')->whereRaw('char_length(transaction_reference) > 100')->count();
        if ($tooLong > 0) {
            throw new RuntimeException("{$tooLong} service fee payment reference(s) exceed 100 characters; shorten them before migrating.");
        }

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->foreignId('service_fee_id')->nullable()->after('account_adjustment_id')->constrained('service_fees')->restrictOnDelete();
            $table->unique(['payment_id', 'service_fee_id'], 'payment_allocations_payment_service_fee_unique');
        });
        DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT payment_allocations_one_target_check');
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_one_target_check CHECK ((CASE WHEN bill_id IS NULL THEN 0 ELSE 1 END + CASE WHEN reconnection_request_id IS NULL THEN 0 ELSE 1 END + CASE WHEN account_adjustment_id IS NULL THEN 0 ELSE 1 END + CASE WHEN service_fee_id IS NULL THEN 0 ELSE 1 END) = 1)');

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('legacy_service_fee_payment_id')->nullable()->unique();
        });

        DB::statement(<<<'SQL'
            INSERT INTO payments (payment_number, customer_id, connection_id, amount, method, transaction_reference, paid_at,
                recorded_by, notes, operation_key, operation_payload_hash, legacy_service_fee_payment_id, created_at, updated_at)
            SELECT 'PAY-SF-' || sfp.id, c.customer_id, sf.connection_id, sfp.amount, sfp.method, sfp.transaction_reference,
                sfp.payment_date::timestamp AT TIME ZONE 'UTC', sfp.recorded_by, sfp.notes, sfp.operation_key, sfp.operation_payload_hash,
                sfp.id, sfp.created_at AT TIME ZONE 'UTC', sfp.updated_at AT TIME ZONE 'UTC'
            FROM service_fee_payments sfp
            JOIN service_fees sf ON sf.id = sfp.service_fee_id
            JOIN connections c ON c.id = sf.connection_id
            ORDER BY sfp.id
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO payment_allocations (payment_id, service_fee_id, amount, created_at, updated_at)
            SELECT p.id, sfp.service_fee_id, sfp.amount, p.created_at, p.updated_at
            FROM payments p JOIN service_fee_payments sfp ON sfp.id = p.legacy_service_fee_payment_id
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO payment_allocation_operations (operation_key, payload_hash, payment_allocation_id, amount, allocated_by, allocation_mode, reason, created_at, updated_at)
            SELECT gen_random_uuid()::text,
                encode(sha256(convert_to(json_build_object('payment', p.id, 'service_fee_id', pa.service_fee_id, 'amount', pa.amount)::text, 'UTF8')), 'hex'),
                pa.id, pa.amount, p.recorded_by, 'ADMIN_TARGET', 'Migrated from service_fee_payments', p.created_at, p.updated_at
            FROM payment_allocations pa JOIN payments p ON p.id = pa.payment_id
            WHERE p.legacy_service_fee_payment_id IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        if (DB::table('payment_allocations')->whereNotNull('service_fee_id')
            ->whereNotIn('payment_id', DB::table('payments')->whereNotNull('legacy_service_fee_payment_id')->select('id'))->exists()) {
            throw new RuntimeException('New service fee payments were recorded after the merge; roll back would lose them.');
        }

        $migrated = DB::table('payments')->whereNotNull('legacy_service_fee_payment_id')->select('id');
        $allocations = DB::table('payment_allocations')->whereIn('payment_id', $migrated)->select('id');
        DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocations)->delete();
        DB::table('payment_allocations')->whereIn('payment_id', $migrated)->delete();
        DB::table('payments')->whereNotNull('legacy_service_fee_payment_id')->delete();

        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('legacy_service_fee_payment_id'));
        DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT payment_allocations_one_target_check');
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_one_target_check CHECK ((CASE WHEN bill_id IS NULL THEN 0 ELSE 1 END + CASE WHEN reconnection_request_id IS NULL THEN 0 ELSE 1 END + CASE WHEN account_adjustment_id IS NULL THEN 0 ELSE 1 END) = 1)');
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropUnique('payment_allocations_payment_service_fee_unique');
            $table->dropConstrainedForeignId('service_fee_id');
        });
    }
};

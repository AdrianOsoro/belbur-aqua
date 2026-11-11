<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the read paths that grow with history, and removal of two duplicate indexes.
 *
 * - payment_allocations.service_fee_id: every service-fee balance sums its allocations by this
 *   column; it was only the second column of a unique index, so each fee scanned all allocations.
 * - bills.billing_period: the billing run and dashboard filter a whole month of bills.
 * - bills.due_date for unpaid bills: overdue worklists only need bills that still owe money.
 * - Trigram indexes: customer, connection and meter searches use ILIKE '%term%'.
 * - connections(customer_id, status) existed twice; payments(customer_id) is covered by
 *   payments(customer_id, paid_at, id).
 */
return new class extends Migration
{
    private const TRIGRAM_COLUMNS = [
        'customers' => ['name', 'customer_number', 'phone'],
        'connections' => ['connection_number', 'zone', 'address'],
        'meters' => ['meter_number'],
    ];

    public function up(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->index('service_fee_id', 'payment_allocations_service_fee_id_idx');
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->index('billing_period', 'bills_billing_period_idx');
        });

        Schema::table('connections', function (Blueprint $table) {
            $table->dropIndex('connections_customer_id_status_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_customer_id_idx');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("CREATE INDEX bills_unpaid_due_date_idx ON bills (due_date) WHERE status IN ('UNPAID', 'PARTIALLY_PAID')");

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        foreach (self::TRIGRAM_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("CREATE INDEX {$table}_{$column}_trgm_idx ON {$table} USING gin ({$column} gin_trgm_ops)");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (self::TRIGRAM_COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    DB::statement("DROP INDEX IF EXISTS {$table}_{$column}_trgm_idx");
                }
            }
            // The pg_trgm extension is left installed: other objects may depend on it.
            DB::statement('DROP INDEX IF EXISTS bills_unpaid_due_date_idx');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->index('customer_id', 'payments_customer_id_idx');
        });

        Schema::table('connections', function (Blueprint $table) {
            $table->index(['customer_id', 'status']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->dropIndex('bills_billing_period_idx');
        });

        Schema::table('payment_allocations', function (Blueprint $table) {
            $table->dropIndex('payment_allocations_service_fee_id_idx');
        });
    }
};

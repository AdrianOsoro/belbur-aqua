<?php

use App\Services\AccountSettlementService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The credit that undoes a hand-typed debit, or waives a closed application's fee, points at it by id. It used to
 * be found by its reference text ("UNDO-ADJ-12", "WAIVE-FEE-3"), matched in some thirty places; one place that
 * forgot the match counted an undone debit as overdue. The reference stays, for the statement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->foreignId('undoes_adjustment_id')->nullable()->unique()->constrained('account_adjustments')->restrictOnDelete();
            $table->foreignId('waives_service_fee_id')->nullable()->unique()->constrained('service_fees')->restrictOnDelete();
        });
        $this->backfill();
    }

    /** Link the credits made before the columns, from their reference: the earliest for each, as only one was allowed. */
    public function backfill(): void
    {
        foreach ([[AccountSettlementService::UNDO_PREFIX, 'undoes_adjustment_id', 'account_adjustments'], [AccountSettlementService::WAIVE_PREFIX, 'waives_service_fee_id', 'service_fees']] as [$prefix, $column, $table]) {
            DB::statement(<<<SQL
                UPDATE account_adjustments a SET {$column} = t.target
                  FROM (SELECT MIN(c.id) AS id, c.target
                          FROM (SELECT id, CAST(SUBSTRING(reference FROM CAST(? AS INTEGER)) AS BIGINT) AS target
                                  FROM account_adjustments
                                 WHERE type = 'CREDIT_ADJUSTMENT' AND reference ~ ?) c
                         GROUP BY c.target) t
                 WHERE a.id = t.id AND EXISTS (SELECT 1 FROM {$table} x WHERE x.id = t.target)
                SQL, [strlen($prefix) + 1, '^'.preg_quote($prefix, '/').'[0-9]+$']);
        }
    }

    public function down(): void
    {
        Schema::table('account_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('undoes_adjustment_id');
            $table->dropConstrainedForeignId('waives_service_fee_id');
        });
    }
};

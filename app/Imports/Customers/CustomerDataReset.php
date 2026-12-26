<?php

namespace App\Imports\Customers;

use App\Models\SmsMessage;
use App\Support\ActivityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Start the customer data again from the Google Sheet (owner, 23 Dec 2026: the app ran from 19 Dec without the
 * Sheet's later readings and payments, so it is imported afresh and then run beside the Sheet).
 *
 * Clears customers and everything recorded about them: connections, meters, opening balances, readings, bills,
 * payments, statement imports, plans, notes, the import itself, and what the nightly checks found about them.
 * Keeps staff and their sign-in, settings, zones, tariffs, the plant's own meters, expenses, cash deposits,
 * campaigns and interruptions, backups, the activity log (the reset is recorded in it) and the texts already
 * sent, as the record of what customers were told. A text not yet sent is marked skipped, so it never goes out.
 *
 * IDs are not restarted: a text is keyed to its bill ("bill:12"), so a new bill that reused an old ID would be
 * taken for one already texted.
 *
 * The nightly ledger seal is restarted too. Every sealed bill, payment and adjustment goes, so the old chain
 * would report them all as deleted outside the app for 30 days; the reset is the app's own record of why.
 */
final class CustomerDataReset
{
    /**
     * Cleared, in this order (a table before the tables it points to). Each is cleared whole, but for
     * work_orders: one with no customer or connection (plant work) stays.
     */
    public const CLEARED = [
        'sheet_bills', 'sheet_payments', 'sheet_connection_fee_payments', 'sheet_connection_fees', 'sheet_messages', 'sheet_events',
        'allocation_check_findings', 'payment_allocation_adjustments', 'payment_allocation_operations', 'payment_allocations',
        'reconnection_approvals', 'approval_requests', 'service_fee_payments',
        'payment_many_fits', 'payment_suggestions', 'mpesa_prompts', 'mpesa_transactions', 'mpesa_imports',
        'bank_statement_lines', 'bank_statement_imports',
        'cutover_events', 'account_adjustments',
        'bill_check_findings', 'bill_review_findings', 'estimate_check_findings', 'bill_revisions',
        'reversal_check_findings', 'reading_reversals', 'reading_swap_prompts', 'offline_readings', 'meter_reading_corrections',
        'payments', 'bills', 'meter_readings', 'missed_readings', 'meter_health_scores', 'meter_pattern_findings',
        'service_fees', 'reconnection_requests', 'connection_status_events', 'work_orders',
        'meter_installations', 'customer_import_results', 'customer_import_rows', 'customer_import_tasks', 'customer_import_batches',
        'connections', 'meters',
        'payment_arrangement_instalments', 'payment_arrangements', 'collection_holds', 'collection_priorities',
        'customer_notes', 'likely_duplicate_customers', 'statement_link_views', 'statement_links',
        'data_health_acknowledgements', 'data_health_findings', 'data_health_results', 'data_health_runs', 'staff_pattern_findings',
        'customers',
        'bill_reviews', 'billing_period_events', 'billing_periods', 'ledger_seal_days',
    ];

    /**
     * Kept, though they point at a cleared table: the link empties itself (ON DELETE SET NULL) and the row
     * stays. A test fails when a new table points at a cleared one and is on neither list.
     */
    public const KEPT = ['sms_messages', 'cash_deposits'];

    /** Not sent yet, so marked skipped: none may go out about a customer who is no longer there. */
    private const UNSENT = [SmsMessage::HELD, SmsMessage::QUEUED, SmsMessage::PAUSED, SmsMessage::LOGGED];

    public const SKIPPED_NOTE = 'Not sent: the customer data was reset to be imported again.';

    /** @return array<string, int> rows in each table to clear (non-empty only), and texts not yet sent */
    public function plan(): array
    {
        $counts = [];
        foreach (self::CLEARED as $table) {
            $n = $this->scope($table)->count();
            if ($n > 0) {
                $counts[$table] = $n;
            }
        }
        $unsent = SmsMessage::query()->whereIn('status', self::UNSENT)->count();
        if ($unsent > 0) {
            $counts['sms_messages (not sent yet, marked skipped)'] = $unsent;
        }

        return $counts;
    }

    /**
     * Clear it all in one transaction: either everything goes, or nothing does.
     *
     * @return array<string, int> rows cleared in each table
     */
    public function run(string $by): array
    {
        return DB::transaction(function () use ($by): array {
            // Nothing may be added while it runs (a reading recorded on a phone, a statement upload).
            DB::statement('LOCK TABLE '.implode(', ', self::CLEARED).' IN SHARE ROW EXCLUSIVE MODE');
            $customers = DB::table('customers')->count();
            $skipped = SmsMessage::query()->whereIn('status', self::UNSENT)
                ->update([...SmsMessage::skipped(self::SKIPPED_NOTE), 'updated_at' => now()]);
            // Rows that point at others in the same table, emptied first so the delete order does not matter.
            DB::table('account_adjustments')->whereNotNull('undoes_adjustment_id')->update(['undoes_adjustment_id' => null]);
            DB::table('payments')->where(fn ($q) => $q->whereNotNull('transferred_from_payment_id')->orWhereNotNull('transferred_to_payment_id'))
                ->update(['transferred_from_payment_id' => null, 'transferred_to_payment_id' => null]);
            $cleared = [];
            foreach (self::CLEARED as $table) {
                $n = $this->scope($table)->delete();
                if ($n > 0) {
                    $cleared[$table] = $n;
                }
            }
            // Dashboard figures cached for a few minutes would show the old customers until they expired. Only
            // those: the cache also holds sign-in codes already used and the queue's restart signal.
            DB::table('cache')->where('key', 'like', '%lw_computed.%')->delete();
            // As "before → after" for each table, so the log shows what there was.
            $changes = array_map(fn (int $n): array => [$n, 0], $cleared);
            if ($skipped > 0) {
                $changes['texts not sent yet'] = [$skipped, 0];
            }
            ActivityLog::record('customer data reset', null, $changes,
                "Customer data cleared to be imported again from the Google Sheet ({$customers} customers), by {$by}.");

            return $cleared + ($skipped > 0 ? ['sms_messages (marked skipped)' => $skipped] : []);
        });
    }

    private function scope(string $table): Builder
    {
        $query = DB::table($table);

        return $table === 'work_orders'
            ? $query->where(fn ($q) => $q->whereNotNull('customer_id')->orWhereNotNull('connection_id'))
            : $query;
    }
}

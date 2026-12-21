<?php

namespace App\Queries;

use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The money records for ledger-seal (belbur-aqua-rust, crates/ledger-seal), which fingerprints them each night and
 * finds any changed outside the app.
 *
 * Each record is a FIXED list of its money facts. Fields that change by design are left out (a bill's status; a
 * payment's reversal and transfer links; an adjustment's undo link), and a column added later is not sealed until
 * it is added here on purpose: a new column in a record's hash would make every record look changed.
 *
 * Format 1: {"format": 1, "sealed_on", "days": [{sealed_on, root, changes}], "records": [{key, fields}],
 * "explained": [key]}. "explained": the bills corrected through a bill revision since the last seal (the app's own
 * trail for a change to a bill's charges).
 *
 * A bill whose reading was reversed (ReadingReversalService) is still exported, from the copy kept in
 * reading_reversals: the same facts give the same fingerprint, so a reversal is not reported as a bill deleted
 * outside the app, and the kept copy stays under the seal too. A bill removed any other way is still reported.
 */
final class LedgerExport
{
    public const FORMAT = 1;

    private const BILL_FIELDS = ['bill_number', 'connection_id', 'meter_reading_id', 'tariff_schedule_id', 'billing_period', 'previous_reading',
        'current_reading', 'consumption', 'rate_per_m3', 'consumption_charge', 'standing_fee', 'total_charges', 'months_covered', 'due_date'];

    private const PAYMENT_FIELDS = ['payment_number', 'customer_id', 'connection_id', 'amount', 'method', 'transaction_reference', 'paid_at', 'recorded_by'];

    private const ADJUSTMENT_FIELDS = ['customer_id', 'connection_id', 'type', 'category', 'amount', 'adjustment_date', 'reference', 'created_by'];

    /**
     * @param  resource  $stream
     * @return int records written
     */
    public function write($stream, string $sealedOn): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $days = DB::table('ledger_seal_days')->orderBy('sealed_on')->get(['sealed_on', 'root', 'changes', 'created_at']);
        $last = $days->last();
        fwrite($stream, '{"format":'.self::FORMAT.',"sealed_on":'.json_encode($sealedOn, $flags).',"days":[');
        foreach ($days as $i => $day) {
            fwrite($stream, ($i === 0 ? '' : ',').'{"sealed_on":'.json_encode(substr((string) $day->sealed_on, 0, 10), $flags)
                .',"root":'.json_encode((string) $day->root, $flags).',"changes":'.$day->changes.'}');
        }
        fwrite($stream, '],"records":[');
        $count = 0;
        foreach ([['bills', 'bill', self::BILL_FIELDS], ['payments', 'payment', self::PAYMENT_FIELDS], ['account_adjustments', 'adjustment', self::ADJUSTMENT_FIELDS]] as [$table, $kind, $fields]) {
            foreach (DB::table($table)->select(['id', ...$fields])->lazyById(1000) as $row) {
                $values = [];
                foreach ($fields as $field) {
                    $values[$field] = $row->{$field} === null ? null : (string) $row->{$field};
                }
                fwrite($stream, ($count++ === 0 ? '' : ',').json_encode(['key' => $kind.':'.$row->id, 'fields' => $values], $flags));
            }
        }
        foreach ($this->reversedBills()->select(['id', 'bill_id', 'snapshot'])->lazyById(500) as $reversal) {
            $bill = (array) (json_decode((string) $reversal->snapshot, true, flags: JSON_THROW_ON_ERROR)['bill'] ?? []);
            $values = [];
            foreach (self::BILL_FIELDS as $field) {
                $values[$field] = isset($bill[$field]) ? (string) $bill[$field] : null;
            }
            fwrite($stream, ($count++ === 0 ? '' : ',').json_encode(['key' => 'bill:'.$reversal->bill_id, 'fields' => $values], $flags));
        }
        // The app's own trail: bills corrected (a bill revision) since the last seal was made.
        $explained = $last === null ? [] : DB::table('bill_revisions')->where('created_at', '>', $last->created_at)
            ->distinct()->orderBy('bill_id')->pluck('bill_id')->map(fn ($id): string => 'bill:'.$id)->all();
        // (Corrected and then reversed since the last seal: its revisions went with it.)
        if ($last !== null) {
            foreach ($this->reversedBills()->where('reversed_at', '>', $last->created_at)
                ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements(snapshot->'bill_revisions') v WHERE (v->>'created_at')::timestamp AT TIME ZONE 'UTC' > ?)", [$last->created_at])
                ->orderBy('bill_id')->pluck('bill_id') as $id) {
                $explained[] = 'bill:'.$id;
            }
        }
        fwrite($stream, '],"explained":'.json_encode($explained, $flags).'}');

        return $count;
    }

    /** Reversed bills. (Not one put back in the bills table by hand: that row is exported as it is, and compared.) */
    private function reversedBills(): Builder
    {
        return DB::table('reading_reversals')->whereNotNull('bill_id')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('bills')->whereColumn('bills.id', 'reading_reversals.bill_id'));
    }

    /** Tonight in Nairobi: the business day being sealed. */
    public static function tonight(): string
    {
        return BusinessDate::today()->toDateString();
    }
}

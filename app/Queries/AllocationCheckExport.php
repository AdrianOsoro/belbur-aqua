<?php

namespace App\Queries;

use App\Enums\AdjustmentType;
use App\Enums\BillStatus;
use App\Support\Decimal;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Payments, charges and every change to how payments were spread over them, as allocation-checker (belbur-aqua-rust,
 * crates/allocation-checker) reads them, so it can replay each customer's money in order and report an allocation
 * whose logged history does not add up, a payment or charge holding more than it should, or an oldest-first step
 * that skipped an older payment or an older charge (PaymentService::eligibleCharges() and applyCustomerCredit()).
 *
 * Ids, amounts and times only: no names or phone numbers. Times are UTC instants as the database keeps them (whole
 * seconds), in EstimateCheckExport::instant()'s form. Charges carry what their place in the order depended on and
 * when it changed: a bill's total and due date before each correction, a cancelled reconnection's fee, the
 * approval that let a fee stay unpaid, the credit that undid a debit.
 *
 * Format 1:
 *   {"format": 1, "exported_at", "check_since": instant|null,
 *    "payments": [{id, customer_id, amount, paid_at, created_at, reversed_at}],
 *    "charges": [{type ("bill_id", "reconnection_request_id", "account_adjustment_id", "service_fee_id"), id, customer_id,
 *                 date, amount, due_date, brought_forward, void, voided_at, fifo (oldest-first may pay it), created_at,
 *                 changes: [{at, amount, due_date}] (what it was before each change, oldest first),
 *                 undone_at, cancelled_at, approvals: [{at, unpaid_fee}]}],
 *    "allocations": [{id, payment_id, type, target_id, amount}],
 *    "increases": [{id, allocation_id, amount, mode ("FIFO" or "ADMIN_TARGET"), at}],
 *    "decreases": [{id, allocation_id, previous, new, at}],
 *    "reversed_readings": [{customer_id, at}]}
 */
final class AllocationCheckExport
{
    public const FORMAT = 1;

    /**
     * @param  resource  $stream
     * @return int payments in the export
     */
    public function write($stream): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $since = config('billing.allocation_check_since');
        $header = [
            'format' => self::FORMAT,
            'exported_at' => EstimateCheckExport::instant(now()),
            'check_since' => is_string($since) && $since !== '' ? EstimateCheckExport::instant($since) : null,
        ];
        fwrite($stream, substr(json_encode($header, $flags), 0, -1));
        $payments = 0;
        foreach (['payments' => $this->payments(), 'charges' => $this->charges(), 'allocations' => $this->allocations(),
            'increases' => $this->increases(), 'decreases' => $this->decreases(), 'reversed_readings' => $this->reversedReadings()] as $key => $rows) {
            fwrite($stream, ',"'.$key.'":[');
            $first = true;
            foreach ($rows as $row) {
                fwrite($stream, ($first ? "\n" : ",\n").json_encode($row, $flags));
                $first = false;
                $payments += $key === 'payments' ? 1 : 0;
            }
            fwrite($stream, "\n]");
        }
        fwrite($stream, "}\n");

        return $payments;
    }

    /** @return Generator<array<string, mixed>> */
    private function payments(): Generator
    {
        foreach (DB::table('payments')->select(['id', 'customer_id', 'amount', 'paid_at', 'created_at', 'reversed_at'])->lazyById(1000) as $p) {
            yield ['id' => (int) $p->id, 'customer_id' => (int) $p->customer_id, 'amount' => (string) $p->amount,
                'paid_at' => self::at($p->paid_at), 'created_at' => self::at($p->created_at), 'reversed_at' => self::maybe($p->reversed_at)];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function charges(): Generator
    {
        // Bills: the connection's customer; each correction kept the bill's total and due date before it.
        $revisions = DB::table('bill_revisions')->orderBy('created_at')->orderBy('id')->get(['bill_id', 'before', 'created_at'])->groupBy('bill_id');
        $bills = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->select(['b.id', 'c.customer_id', 'b.billing_period', 'b.total_charges', 'b.due_date', 'b.status', 'b.created_at', 'b.updated_at'])->lazyById(1000, 'b.id', 'id');
        foreach ($bills as $b) {
            $changes = [];
            foreach ($revisions->get($b->id, collect()) as $revision) {
                $before = json_decode((string) $revision->before, true, flags: JSON_THROW_ON_ERROR);
                $changes[] = ['at' => self::at($revision->created_at), 'amount' => (string) $before['total_charges'], 'due_date' => self::date($before['due_date'])];
            }
            yield array_merge(self::charge('bill_id', $b->id, $b->customer_id, $b->billing_period, $b->total_charges, $b->created_at), [
                'due_date' => self::date($b->due_date), // No step of the app voids a bill: its last change is taken as when it became void.
                'void' => $b->status === BillStatus::Void->value, 'voided_at' => $b->status === BillStatus::Void->value ? self::at($b->updated_at) : null, 'changes' => $changes,
            ]);
        }

        // Reconnection fees: a cancelled one's fee was set to 0, the fee before it is in the activity log.
        $cancelled = DB::table('activity_log')->where('subject_type', 'ReconnectionRequest')->where('action', 'cancelled')
            ->selectRaw("subject_id, changes->'fee_amount'->>0 AS fee")->pluck('fee', 'subject_id');
        $approvals = DB::table('reconnection_approvals')->orderBy('approved_at')->orderBy('id')->get(['reconnection_request_id', 'approved_at', 'allow_unpaid_fee'])->groupBy('reconnection_request_id');
        foreach (DB::table('reconnection_requests')->select(['id', 'customer_id', 'assessed_at', 'fee_amount', 'cancelled_at', 'created_at'])->lazyById(1000) as $r) {
            $fee = $cancelled[(string) $r->id] ?? null;
            yield array_merge(self::charge('reconnection_request_id', $r->id, $r->customer_id, $r->assessed_at, $r->fee_amount, $r->created_at), [
                'cancelled_at' => self::maybe($r->cancelled_at),
                'changes' => $r->cancelled_at !== null && is_string($fee) ? [['at' => self::at($r->cancelled_at), 'amount' => $fee, 'due_date' => null]] : [],
                'approvals' => $approvals->get($r->id, collect())->map(fn ($a) => ['at' => self::at($a->approved_at), 'unpaid_fee' => (bool) $a->allow_unpaid_fee])->values()->all(),
            ]);
        }

        // Opening balances and debits (credits are not charges); undone when a credit names it.
        $undone = DB::table('account_adjustments')->whereNotNull('undoes_adjustment_id')->groupBy('undoes_adjustment_id')
            ->selectRaw('undoes_adjustment_id, MIN(created_at) AS at')->pluck('at', 'undoes_adjustment_id');
        $adjustments = DB::table('account_adjustments')->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value])
            ->select(['id', 'customer_id', 'type', 'adjustment_date', 'amount', 'created_at'])->lazyById(1000);
        foreach ($adjustments as $a) {
            yield array_merge(self::charge('account_adjustment_id', $a->id, $a->customer_id, $a->adjustment_date, $a->amount, $a->created_at), [
                'brought_forward' => $a->type === AdjustmentType::OpeningBalance->value, 'undone_at' => self::maybe($undone[$a->id] ?? null),
            ]);
        }

        // New-service fees: only an administrator aims a payment at one; oldest-first never pays it.
        $fees = DB::table('service_fees as f')->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->select(['f.id', 'c.customer_id', 'f.assessed_at', 'f.standard_fee', 'f.piping_fee', 'f.created_at'])->lazyById(1000, 'f.id', 'id');
        foreach ($fees as $f) {
            yield array_merge(self::charge('service_fee_id', $f->id, $f->customer_id, $f->assessed_at, Decimal::add((string) $f->standard_fee, (string) $f->piping_fee), $f->created_at), ['fifo' => false]);
        }
    }

    /** @return array<string, mixed> */
    private static function charge(string $type, mixed $id, mixed $customer, mixed $date, mixed $amount, mixed $created): array
    {
        return ['type' => $type, 'id' => (int) $id, 'customer_id' => (int) $customer, 'date' => self::date($date), 'amount' => (string) $amount,
            'due_date' => null, 'brought_forward' => false, 'void' => false, 'voided_at' => null, 'fifo' => true, 'created_at' => self::at($created),
            'changes' => [], 'undone_at' => null, 'cancelled_at' => null, 'approvals' => []];
    }

    /** @return Generator<array<string, mixed>> */
    private function allocations(): Generator
    {
        $rows = DB::table('payment_allocations')->select(['id', 'payment_id', 'bill_id', 'reconnection_request_id', 'account_adjustment_id', 'service_fee_id', 'amount'])->lazyById(1000);
        foreach ($rows as $a) {
            $type = match (true) {
                $a->bill_id !== null => 'bill_id',
                $a->reconnection_request_id !== null => 'reconnection_request_id',
                $a->service_fee_id !== null => 'service_fee_id',
                default => 'account_adjustment_id',
            };
            yield ['id' => (int) $a->id, 'payment_id' => (int) $a->payment_id, 'type' => $type, 'target_id' => (int) $a->{$type}, 'amount' => (string) $a->amount];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function increases(): Generator
    {
        foreach (DB::table('payment_allocation_operations')->select(['id', 'payment_allocation_id', 'amount', 'allocation_mode', 'created_at'])->lazyById(1000) as $o) {
            yield ['id' => (int) $o->id, 'allocation_id' => (int) $o->payment_allocation_id, 'amount' => (string) $o->amount,
                'mode' => (string) ($o->allocation_mode ?? 'FIFO'), 'at' => self::at($o->created_at)];
        }
    }

    /** @return Generator<array<string, mixed>> */
    private function decreases(): Generator
    {
        foreach (DB::table('payment_allocation_adjustments')->select(['id', 'payment_allocation_id', 'previous_amount', 'new_amount', 'created_at'])->lazyById(1000) as $d) {
            yield ['id' => (int) $d->id, 'allocation_id' => (int) $d->payment_allocation_id, 'previous' => (string) $d->previous_amount,
                'new' => (string) $d->new_amount, 'at' => self::at($d->created_at)];
        }
    }

    /**
     * A reversed reading took its bill and the payments' allocations on it away, with their history: the checker
     * leaves those customers out.
     *
     * @return Generator<array<string, mixed>>
     */
    private function reversedReadings(): Generator
    {
        foreach (DB::table('reading_reversals')->select(['id', 'customer_id', 'reversed_at'])->lazyById(1000) as $r) {
            yield ['customer_id' => (int) $r->customer_id, 'at' => self::at($r->reversed_at)];
        }
    }

    private static function at(mixed $value): string
    {
        return EstimateCheckExport::instant($value);
    }

    private static function maybe(mixed $value): ?string
    {
        return $value === null ? null : EstimateCheckExport::instant($value);
    }

    private static function date(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }
}

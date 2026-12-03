<?php

namespace App\Queries;

use App\Models\AccountAdjustment;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What staff did through the app over the last WINDOW_DAYS days, for audit-patterns (belbur-aqua-rust,
 * crates/audit-patterns), which looks for staff actions worth a look: many readings lowered or credits given against
 * colleagues, amounts bunched just under (or split around) the approval limit, month-end credits, quick reversals of
 * one's own payments, changes made at night.
 *
 * Format 1: {"format": 1, "from", "to" (Nairobi dates), "approval_threshold_cents" (null: no limit),
 *   "staff": [{user_id, role, active, work: {readings, payments, adjustments, corrections, offline_resolved, logged}}],
 *   "corrections": [{id, by, at, kind (manual | estimate_true_up | estimate_replaced), previous, corrected, bill_change_cents}],
 *   "adjustments": [{id, by, approved_by, at, customer, kind (credit | write_off | refund | debit), amount_cents}],
 *   "reversals": [{payment_id, recorded_by, recorded_at, by, approved_by, at, customer, moved, amount_cents}]}
 * Times are Nairobi wall times ("2026-11-30T22:15:00"), money in cents, readings in ten-thousandths of a m³.
 *
 * Staff are user ids and roles only (no names, emails or phones; the app shows names) and customers their customer
 * numbers. The automatic (system) account is left out: what it does is nobody's choice. An action another
 * administrator approved (ApprovalService) is carried out in the approver's name; here it counts for the one who
 * asked, with the approver beside it.
 */
final class StaffActionsExport
{
    public const FORMAT = 1;

    public const WINDOW_DAYS = 90;

    /** How the correction service words the reasons it writes itself (MeterReadingCorrectionService). */
    private const TRUE_UP_REASON = 'Estimate trued up:%';

    private const REPLACED_REASON = 'Actual reading taken for a month billed on an estimate%';

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->to = BusinessDate::today();
        $this->from = $this->to->subDays(self::WINDOW_DAYS);
        $threshold = (string) config('billing.approval_threshold', '0');

        return [
            'format' => self::FORMAT,
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            // 0 in Settings means no limit (ApprovalService::needed()).
            'approval_threshold_cents' => is_numeric($threshold) && Decimal::compare($threshold, '0') > 0 ? self::cents($threshold) : null,
            'staff' => $this->staff(),
            'corrections' => $this->corrections(),
            'adjustments' => $this->adjustments(),
            'reversals' => $this->reversals(),
        ];
    }

    /**
     * @param  resource  $stream
     * @return int staff written
     */
    public function write($stream): int
    {
        $export = $this->build();
        fwrite($stream, json_encode($export, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

        return count($export['staff']);
    }

    /** @return list<array{user_id: int, role: string, active: bool, work: array<string, int>}> */
    private function staff(): array
    {
        // Everything the app records with each person's name in the window: the denominator of every rate.
        $counts = [
            'readings' => $this->countBy('meter_readings', 'recorded_by', 'created_at', false),
            'payments' => $this->countBy('payments', 'recorded_by', 'created_at', false, fn (Builder $q) => $q->whereNull('transferred_from_payment_id')),
            'adjustments' => $this->countBy('account_adjustments', 'created_by', 'created_at', false),
            'corrections' => $this->countBy('meter_reading_corrections', 'corrected_by', 'created_at', true),
            'offline_resolved' => $this->countBy('offline_readings', 'resolved_by', 'resolved_at', true),
            'logged' => $this->countBy('activity_log', 'actor_id', 'created_at', false),
        ];

        return array_values(DB::table('users')->where('is_system', false)->orderBy('id')->get(['id', 'role', 'active'])
            ->map(fn (\stdClass $user): array => [
                'user_id' => (int) $user->id, 'role' => (string) $user->role, 'active' => (bool) $user->active,
                'work' => array_map(fn (array $byUser): int => $byUser[(int) $user->id] ?? 0, $counts),
            ])->all());
    }

    /**
     * Rows per person in the window.
     *
     * @param  literal-string  $user
     * @param  (callable(Builder): mixed)|null  $where
     * @return array<int, int>
     */
    private function countBy(string $table, string $user, string $at, bool $withTimeZone, ?callable $where = null): array
    {
        $query = DB::table($table)->whereNotNull($user)->selectRaw("{$user} AS user_id, COUNT(*) AS n")->groupBy($user);
        $this->within($query, $at, $withTimeZone);
        if ($where !== null) {
            $where($query);
        }

        return $query->pluck('n', 'user_id')->map(fn ($n): int => (int) $n)->all();
    }

    /**
     * From the start of the first day to now, Nairobi time. A timestamptz column is compared with instants; a plain
     * timestamp column holds UTC wall times (the app runs in UTC), so it is compared with those.
     */
    private function within(Builder $query, string $column, bool $withTimeZone): void
    {
        $start = $this->from->setTimezone(BusinessDate::timezone())->startOfDay();
        $query->where($column, '>=', $withTimeZone ? BusinessDate::instant($start) : $start->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * SQL for a Nairobi wall time from a timestamptz (or a UTC timestamp) column.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    private static function local(string $column, bool $withTimeZone): string
    {
        $instant = $withTimeZone ? $column : "({$column} AT TIME ZONE 'UTC')";

        return "to_char({$instant} AT TIME ZONE ?, 'YYYY-MM-DD\"T\"HH24:MI:SS')";
    }

    /** @return list<array<string, mixed>> */
    private function corrections(): array
    {
        $query = DB::table('meter_reading_corrections as c')
            ->join('users as u', 'u.id', '=', 'c.corrected_by')->where('u.is_system', false)
            ->selectRaw('c.id, c.corrected_by, '.self::local('c.created_at', true).' AS at, c.reason,
                CAST(ROUND(c.previous_value * 10000) AS BIGINT) AS previous, CAST(ROUND(c.corrected_value * 10000) AS BIGINT) AS corrected,
                COALESCE((SELECT CAST(ROUND(SUM(CAST(r.after->>\'total_charges\' AS NUMERIC) - CAST(r.before->>\'total_charges\' AS NUMERIC)) * 100) AS BIGINT)
                    FROM bill_revisions r WHERE r.meter_reading_correction_id = c.id), 0) AS bill_change_cents', [BusinessDate::timezone()])
            ->orderBy('c.id');
        $this->within($query, 'c.created_at', true);

        return array_values($query->get()->map(fn (\stdClass $c): array => [
            'id' => (int) $c->id, 'by' => (int) $c->corrected_by, 'at' => (string) $c->at,
            // Estimates trued up or replaced are made by recording a reading, not chosen at Reading corrections.
            'kind' => match (true) {
                self::like((string) $c->reason, self::TRUE_UP_REASON) => 'estimate_true_up',
                self::like((string) $c->reason, self::REPLACED_REASON) => 'estimate_replaced',
                default => 'manual',
            },
            'previous' => (int) $c->previous, 'corrected' => (int) $c->corrected, 'bill_change_cents' => (int) $c->bill_change_cents,
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function adjustments(): array
    {
        $approved = DB::table('approval_requests')->where('status', 'APPROVED')->select('id', 'requested_by');
        $query = DB::table('account_adjustments as a')
            ->join('users as u', 'u.id', '=', 'a.created_by')->where('u.is_system', false)
            ->join('customers as customer', 'customer.id', '=', 'a.customer_id')
            // Carried out on approval: ApprovalService gives it the key "approval-<request id>".
            ->leftJoinSub($approved, 'ar', fn ($join) => $join->whereRaw("a.operation_key ~ '^approval-[0-9]+$'")
                ->whereRaw('ar.id = CAST(substring(a.operation_key from 10) AS BIGINT)'))
            // Opening balances and the go-live credits are the old system's figures, not anyone's choice now.
            ->where('a.type', '<>', 'OPENING_BALANCE')
            ->where(fn ($q) => $q->whereNull('a.reference')->orWhere('a.reference', 'not like', 'CUTOVER-%'))
            ->selectRaw('a.id, a.created_by, ar.requested_by, a.type, a.category, customer.customer_number,
                CAST(ROUND(a.amount * 100) AS BIGINT) AS cents, '.self::local('a.created_at', false).' AS at', [BusinessDate::timezone()])
            ->orderBy('a.id');
        // An early-payment discount (and taking it back) is earned by paying in time, not given by anyone: it is
        // written in the name of whoever recorded the payment, so counting it would make a cashier look generous.
        $query->where(fn ($q) => $q->whereNull('a.category')->orWhereNotIn('a.category', [AccountAdjustment::EARLY_DISCOUNT, AccountAdjustment::EARLY_DISCOUNT_BACK]));
        $this->within($query, 'a.created_at', false);

        return array_values($query->get()->map(fn (\stdClass $a): array => [
            'id' => (int) $a->id,
            'by' => (int) ($a->requested_by ?? $a->created_by),
            'approved_by' => $a->requested_by !== null ? (int) $a->created_by : null,
            'at' => (string) $a->at, 'customer' => (string) $a->customer_number,
            'kind' => match ([(string) $a->type, $a->category]) {
                ['CREDIT_ADJUSTMENT', 'WRITE_OFF'] => 'write_off',
                ['DEBIT_ADJUSTMENT', 'REFUND'] => 'refund',
                ['CREDIT_ADJUSTMENT', null] => 'credit',
                default => 'debit',
            },
            'amount_cents' => (int) $a->cents,
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function reversals(): array
    {
        // One approved request carried out per payment (a second could not be: the payment was already reversed).
        $approved = DB::table('approval_requests')->where('status', 'APPROVED')->whereIn('kind', ['REVERSAL', 'TRANSFER'])
            ->whereNotNull('payment_id')->selectRaw('payment_id, MIN(requested_by) AS requested_by')->groupBy('payment_id');
        $query = DB::table('payments as p')
            ->join('users as reverser', 'reverser.id', '=', 'p.reversed_by')->where('reverser.is_system', false)
            ->leftJoin('users as recorder', 'recorder.id', '=', 'p.recorded_by')
            ->join('customers as customer', 'customer.id', '=', 'p.customer_id')
            ->leftJoinSub($approved, 'ar', 'ar.payment_id', '=', 'p.id')
            ->whereNotNull('p.reversed_at')
            ->selectRaw('p.id, p.reversed_by, ar.requested_by, CASE WHEN recorder.is_system THEN NULL ELSE p.recorded_by END AS recorded_by,
                '.self::local('p.created_at', false).' AS recorded_at, '.self::local('p.reversed_at', true).' AS at,
                customer.customer_number, p.transferred_to_payment_id IS NOT NULL AS moved, CAST(ROUND(p.amount * 100) AS BIGINT) AS cents',
                [BusinessDate::timezone(), BusinessDate::timezone()])
            ->orderBy('p.id');
        $this->within($query, 'p.reversed_at', true);

        return array_values($query->get()->map(fn (\stdClass $p): array => [
            'payment_id' => (int) $p->id,
            'recorded_by' => $p->recorded_by !== null ? (int) $p->recorded_by : null,
            'recorded_at' => (string) $p->recorded_at,
            'by' => (int) ($p->requested_by ?? $p->reversed_by),
            'approved_by' => $p->requested_by !== null ? (int) $p->reversed_by : null,
            'at' => (string) $p->at, 'customer' => (string) $p->customer_number, 'moved' => (bool) $p->moved,
            'amount_cents' => (int) $p->cents,
        ])->all());
    }

    private static function cents(string $amount): int
    {
        return (int) Decimal::multiply(Decimal::nonNegative($amount, 2), '100', 0);
    }

    private static function like(string $text, string $pattern): bool
    {
        return str_starts_with($text, rtrim($pattern, '%'));
    }
}

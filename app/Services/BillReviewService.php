<?php

namespace App\Services;

use App\Queries\BillReviewExport;
use App\Support\Automation;
use App\Support\BusinessDate;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Ranks a billing month's bills by what is at stake if they are wrong, with bill-review (belbur-aqua-rust), and
 * keeps the ones worth checking first in bill_review_findings: the billing run lists them, and Bill texts to
 * approve marks their held texts, so the office checks the riskiest before the texts go out. Only reads billing
 * data; it never holds, sends or changes a text or a bill.
 *
 * Optional: without the binary (config billing.bill_review_binary) it does nothing, and both pages are as before.
 */
final class BillReviewService
{
    public const KINDS = ['high_use', 'low_use', 'zero_use', 'zone_high', 'zone_low', 'estimates_in_a_row', 'total_jump', 'first_bill_large'];

    public function __construct(private readonly BillReviewExport $export) {}

    public function binary(): string
    {
        return (string) config('billing.bill_review_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /**
     * The months worth reviewing now: the month readings are being taken for, and the month before while it is
     * not closed (its texts may still be waiting: the billing run shows it in the week after its round ends).
     *
     * @return list<CarbonImmutable>
     */
    public function openMonths(): array
    {
        $open = ReadingRound::openMonth()->startOfMonth();
        $previous = $open->subMonthNoOverflow();
        $periods = app(BillingPeriodService::class);

        return array_values(array_filter([$previous, $open], fn (CarbonImmutable $month) => ! $periods->isClosed($month)));
    }

    /** @return array{reviewed: int, flagged: int, listed: int}|null null when bill-review is not installed */
    public function run(CarbonImmutable $period): ?array
    {
        if (! $this->installed()) {
            return null;
        }
        $export = $this->export->export($period);
        $result = Process::timeout(120)->input(json_encode($export, JSON_THROW_ON_ERROR))->run([$this->binary(), '--json', '-']);
        // Exit 1 means bills to check, not failure.
        if (! in_array($result->exitCode(), [0, 1], true)) {
            throw new RuntimeException('bill-review failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }
        $report = json_decode($result->output(), true);
        $this->keep($export, is_array($report) ? $report : null);

        return ['reviewed' => count($export['bills']), 'flagged' => (int) ($report['flagged'] ?? 0), 'listed' => count($report['bills'] ?? [])];
    }

    /**
     * Review one month now, logged as a run of billing:review-bills (System health shows its last run): after
     * Estimate all, and from the billing run's Check again. Errors are passed on for the caller to say.
     *
     * @return array{reviewed: int, flagged: int, listed: int}|null null when bill-review is not installed
     */
    public function runLogged(CarbonImmutable $period): ?array
    {
        if (! $this->installed()) {
            return null;
        }

        $result = ['reviewed' => 0, 'flagged' => 0, 'listed' => 0];
        Automation::run('billing:review-bills', function () use ($period, &$result) {
            $result = $this->run($period) ?? $result;

            return 'Bill review: '.$period->format('F Y').': '.$result['reviewed'].' bills reviewed, '.$result['flagged'].' worth checking first.';
        });

        return $result;
    }

    /**
     * Check every field of the report against the export it answers, then replace the month's findings with it.
     * Anything out of place refuses the whole report, and the month's last good review stays: a half-read report
     * would mark the wrong texts or leave risky ones unmarked.
     *
     * @param  array{format: int, period: string, bills: list<array<string, mixed>>}  $export
     * @param  array<mixed>|null  $report
     */
    public function keep(array $export, ?array $report): void
    {
        $sent = [];
        foreach ($export['bills'] as $bill) {
            $sent[(int) $bill['bill_id']] = $bill;
        }
        if ($report === null) {
            self::refuse('not JSON');
        }
        if (($report['format'] ?? null) !== BillReviewExport::FORMAT || ($report['period'] ?? null) !== $export['period']) {
            self::refuse('another format or month');
        }
        if (($report['bills_reviewed'] ?? null) !== count($sent)) {
            self::refuse('it did not review every bill sent');
        }
        $flagged = $report['flagged'] ?? null;
        $bills = $report['bills'] ?? null;
        if (! is_array($bills) || ! array_is_list($bills) || ! is_int($flagged) || $flagged < count($bills) || $flagged > count($sent)) {
            self::refuse('the counts do not add up');
        }

        $rows = [];
        $previousStake = PHP_INT_MAX;
        foreach ($bills as $listed) {
            $id = is_array($listed) ? ($listed['bill_id'] ?? null) : null;
            if (! is_int($id) || ! isset($sent[$id]) || isset($rows[$id]) || ($listed['connection_id'] ?? null) !== $sent[$id]['connection_id']) {
                self::refuse('a bill that was not sent, or listed twice');
            }
            $stake = $listed['at_stake_cents'] ?? null;
            $reasons = $listed['reasons'] ?? null;
            if (! is_int($stake) || $stake < 0 || $stake > $previousStake || ! is_array($reasons) || $reasons === [] || ! array_is_list($reasons)) {
                self::refuse('a bill without reasons, or out of order');
            }
            $kept = [];
            foreach ($reasons as $reason) {
                if (! is_array($reason) || ! in_array($reason['kind'] ?? null, self::KINDS, true)
                    || ! is_string($reason['detail'] ?? null) || trim($reason['detail']) === '' || mb_strlen($reason['detail']) > 1000
                    || ! is_int($reason['at_stake_cents'] ?? null) || $reason['at_stake_cents'] < 0) {
                    self::refuse('a reason this app does not know');
                }
                $kept[] = ['kind' => $reason['kind'], 'detail' => $reason['detail'], 'at_stake' => self::money($reason['at_stake_cents'])];
            }
            if (max(array_column($reasons, 'at_stake_cents')) !== $stake) {
                self::refuse('a bill whose sum at stake is not its largest reason\'s');
            }
            $previousStake = $stake;
            $rows[$id] = [
                'billing_period' => $export['period'], 'bill_id' => $id, 'connection_id' => $sent[$id]['connection_id'],
                'rank' => count($rows) + 1, 'at_stake' => self::money($stake),
                'consumption' => $sent[$id]['consumption'], 'total_charges' => self::money($sent[$id]['total_cents']),
                'reasons' => json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ];
        }

        DB::transaction(function () use ($export, $rows, $flagged) {
            DB::table('bill_review_findings')->where('billing_period', $export['period'])->delete();
            // (A bill voided or removed while the tool ran is left out, not a failed insert.)
            $exists = DB::table('bills')->whereIn('id', array_keys($rows))->where('status', '<>', 'VOID')->pluck('id')->map(fn ($id): int => (int) $id)->flip();
            foreach (array_chunk(array_values(array_filter($rows, fn (array $row) => $exists->has($row['bill_id']))), 200) as $chunk) {
                DB::table('bill_review_findings')->insert($chunk);
            }
            DB::table('bill_reviews')->updateOrInsert(['billing_period' => $export['period']], [
                'bills_reviewed' => count($export['bills']), 'flagged' => $flagged, 'reviewed_at' => BusinessDate::instant(BusinessDate::now()),
            ]);
        });
    }

    /**
     * The month's last review, or null when none ran.
     *
     * @return object{reviewed_at: CarbonImmutable, bills_reviewed: int, flagged: int}|null
     */
    public function lastReview(CarbonImmutable $period): ?object
    {
        $row = DB::table('bill_reviews')->whereDate('billing_period', $period->startOfMonth()->toDateString())->first();

        return $row === null ? null : (object) [
            'reviewed_at' => CarbonImmutable::parse((string) $row->reviewed_at, 'UTC'),
            'bills_reviewed' => (int) $row->bills_reviewed,
            'flagged' => (int) $row->flagged,
        ];
    }

    /**
     * The month's bills worth checking first, riskiest first, with the customer and whether the bill's text is
     * still waiting. Only findings whose bill still has the water and total that were reviewed: a corrected bill's
     * finding spoke of figures it no longer has.
     *
     * @return Collection<int, \stdClass>
     */
    public function findings(CarbonImmutable $period): Collection
    {
        return DB::table('bill_review_findings as f')
            ->join('bills as b', fn ($join) => $join->on('b.id', '=', 'f.bill_id')->on('b.consumption', '=', 'f.consumption')->on('b.total_charges', '=', 'f.total_charges'))
            ->join('connections as c', 'c.id', '=', 'f.connection_id')
            ->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->whereDate('f.billing_period', $period->startOfMonth()->toDateString())->where('b.status', '<>', 'VOID')
            ->orderBy('f.rank')
            ->select('f.rank', 'f.at_stake', 'f.reasons', 'b.id as bill_id', 'b.bill_number', 'b.consumption', 'b.total_charges',
                'c.connection_number', 'cu.id as customer_id', 'cu.name as customer_name')
            ->selectRaw("EXISTS (SELECT 1 FROM sms_messages m WHERE m.kind = 'bill_issued' AND m.status = 'HELD' AND m.subject_id = b.id AND m.subject_type IN ('bill', 'bill_correction')) AS text_held")
            ->get()
            ->each(function (\stdClass $row) {
                $reasons = json_decode((string) $row->reasons, true);
                $row->reasons = is_array($reasons) ? array_values(array_filter($reasons, 'is_array')) : [];
            });
    }

    /** Findings kept for the month whose bill was corrected since (no longer shown). */
    public function changedSince(CarbonImmutable $period): int
    {
        return DB::table('bill_review_findings as f')->join('bills as b', 'b.id', '=', 'f.bill_id')
            ->whereDate('f.billing_period', $period->startOfMonth()->toDateString())
            ->where(fn ($q) => $q->whereColumn('b.consumption', '<>', 'f.consumption')->orWhereColumn('b.total_charges', '<>', 'f.total_charges')->orWhere('b.status', 'VOID'))
            ->count();
    }

    private static function refuse(string $why): never
    {
        throw new RuntimeException('bill-review gave a report this app cannot read: '.$why.'. The last review is kept.');
    }

    private static function money(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }
}

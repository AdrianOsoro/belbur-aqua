<?php

namespace App\Services;

use App\Models\BillingPeriod;
use App\Models\User;
use App\Queries\BillingRun;
use App\Support\BusinessDate;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a billing month freezes its bills: no new bill and no correction that would change one
 * of its bills. Bill writers take a share lock on the month's row and closing takes an update lock,
 * so a reading cannot slip into a month while it is being closed.
 */
class BillingPeriodService
{
    public function __construct(private BillingRun $run) {}

    /** Whether the month is closed (call inside the bill writer's transaction, after its customer lock). */
    public function isClosed(CarbonInterface $month): bool
    {
        return $this->lockedPeriod($month, forUpdate: false)->isClosed();
    }

    /**
     * The latest closed month in or after $date's month (null: none). A status change dated there would change a
     * month already with the accountant (its missing list, its bills). Takes $date's month lock, as isClosed does.
     */
    public function closedFrom(CarbonInterface $date): ?CarbonImmutable
    {
        // (Each month from $date's up to now, so a close of a later month waits for this change too.)
        for ($month = CarbonImmutable::parse($date->toDateString())->startOfMonth(); $month->lte(BusinessDate::today()); $month = $month->addMonth()) {
            $this->isClosed($month);
        }
        $closed = BillingPeriod::query()->where('status', 'CLOSED')->whereDate('period', '>=', CarbonImmutable::parse($date->toDateString())->startOfMonth()->toDateString())->max('period');

        return $closed === null ? null : CarbonImmutable::parse((string) $closed);
    }

    /** Call inside the bill writer's transaction, after its customer lock. */
    public function assertOpen(CarbonInterface $month, string $field = 'billingPeriod'): void
    {
        if ($this->lockedPeriod($month, forUpdate: false)->isClosed()) {
            throw ValidationException::withMessages([$field => 'Billing for '.$this->label($month).' is closed. Ask an administrator to reopen the month, or record an account adjustment in an open month.']);
        }
    }

    public function close(CarbonInterface $month, User $actor, ?string $reason = null): BillingPeriod
    {
        Staff::admin($actor); // permission first: a meter agent is refused, whatever the month
        $period = $this->month($month);
        // Compare calendar months, not instants: $period is midnight UTC, the business month starts at
        // midnight Nairobi time (3 hours earlier), so an instant comparison called this month "future".
        if ($period->format('Y-m') > BusinessDate::today()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'A future month cannot be closed.']);
        }
        ReadingRound::assertDone($period, 'closing');

        return DB::transaction(function () use ($period, $actor, $reason) {
            $actor = Staff::admin($actor);
            $billingPeriod = $this->lockedPeriod($period, forUpdate: true);
            if ($billingPeriod->isClosed()) {
                throw ValidationException::withMessages(['month' => $this->label($period).' is already closed.']);
            }
            $summary = $this->run->summary($period);
            $reason = filled($reason) ? trim($reason) : null;
            if ($summary['missing_readings'] > 0 && $reason === null) {
                throw ValidationException::withMessages(['reason' => $summary['missing_readings'].' active connection(s) have no billing reading for '.$this->label($period).'. Record them, or give a reason to close anyway.']);
            }
            $snapshot = ['bills' => $summary['bills'], 'total_charges' => $summary['total_charges'], 'missing_readings' => $summary['missing_readings']];

            $billingPeriod->update(['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $actor->id, 'summary' => $snapshot]);
            $billingPeriod->events()->create(['action' => 'CLOSE', 'reason' => $reason, 'summary' => $snapshot, 'acted_by' => $actor->id]);

            return $billingPeriod;
        });
    }

    public function reopen(CarbonInterface $month, User $actor, string $reason): BillingPeriod
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to reopen a closed month.']);
        }

        return DB::transaction(function () use ($month, $actor, $reason) {
            $actor = Staff::admin($actor);
            $billingPeriod = $this->lockedPeriod($month, forUpdate: true);
            if (! $billingPeriod->isClosed()) {
                throw ValidationException::withMessages(['month' => $this->label($month).' is not closed.']);
            }
            $billingPeriod->update(['status' => 'OPEN', 'closed_at' => null, 'closed_by' => null]);
            $billingPeriod->events()->create(['action' => 'REOPEN', 'reason' => $reason, 'acted_by' => $actor->id]);

            return $billingPeriod;
        });
    }

    /**
     * Lock the month: shared for bill writers, exclusive for close and reopen, through an advisory lock on the
     * month. Writers no longer create the month's row (two first bills of a month waited on each other for
     * it); a month without a row is open. Close and reopen create the row under the exclusive lock.
     */
    private function lockedPeriod(CarbonInterface $month, bool $forUpdate): BillingPeriod
    {
        $period = $this->month($month)->toDateString();
        if (! $forUpdate) {
            DB::select('SELECT pg_advisory_xact_lock_shared(hashtext(?))', ['billing-period:'.$period]);

            return BillingPeriod::query()->whereDate('period', $period)->first() ?? new BillingPeriod(['period' => $period, 'status' => 'OPEN']);
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['billing-period:'.$period]);
        DB::table('billing_periods')->insertOrIgnore(['period' => $period, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);

        return BillingPeriod::query()->whereDate('period', $period)->lockForUpdate()->firstOrFail();
    }

    private function month(CarbonInterface $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month->toDateString())->startOfMonth();
    }

    private function label(CarbonInterface $month): string
    {
        return $this->month($month)->format('F Y');
    }
}

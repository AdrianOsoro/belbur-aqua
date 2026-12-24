<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\SmsMessage;
use App\Models\WorkOrder;
use App\Services\AccountService;
use App\Services\CollectionAgreementService;
use App\Sms\Messenger;
use App\Sms\SkipReason;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is due for collection action, under the rules in config/billing.php → collections
 * (decided 2026-11-12: no penalty; disconnection after 30 days overdue and KES 1,000).
 */
final class CollectionsWorklist
{
    /**
     * Active customers with an active connection whose water bills have been overdue longer than the
     * disconnection threshold and add up to at least the minimum: overdue amount, oldest due date,
     * one active connection to act on, and when they were last warned.
     */
    /**
     * @param  array<int, int>|null  $customerIds  only these customers (a decision about one account works out
     *                                             only that account, not every overdue one)
     */
    public function dueForDisconnection(?array $customerIds = null): Builder
    {
        $cutoff = BusinessDate::today()->subDays((int) config('billing.collections.disconnect_after_days', 30))->toDateString();
        // Overdue by the setting's days or more (due on the cutoff day is exactly that many days overdue):
        // water bills and unpaid opening or debit balances alike (AccountService::overdueChargesQuery).
        $overdue = app(AccountService::class)->overdueChargesQuery($cutoff, customerIds: $customerIds);

        $min = (string) config('billing.collections.disconnect_min_arrears', '1000.00');
        // Overdue charges count only as far as the customer really owes for water (credit adjustments reduce the
        // balance without settling bills; fees are not water debt): overdueChargesQuery caps each charge at that
        // already. (A second cap here, after plucking every candidate into PHP, ran the work twice.)
        $owed = 'o.overdue';

        return DB::query()->fromSub($overdue, 'o')
            ->join('customers', 'customers.id', '=', 'o.customer_id')
            ->where('customers.status', 'ACTIVE')
            ->whereRaw("{$owed} >= ?", [$min])
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'customers.phone', 'o.since')
            ->selectRaw("{$owed} AS overdue")
            ->selectSub(DB::table('connections')->select('id')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE')->orderBy('id')->limit(1), 'connection_id')
            // Only a warning about this debt counts: one sent before its oldest bill fell due was about an earlier
            // debt. And only one that can have reached the customer: a skipped (no mobile number) or failed
            // warning used to count, and the field job then said "warned" when nobody was.
            ->selectSub($this->standingWarnings(DB::table('sms_messages')->selectRaw('MAX(created_at)')->whereColumn('customer_id', 'customers.id')->whereNull('copy_of_id')->where('kind', 'disconnection_warning')
                // Paused, held or only logged (texts not live yet) has not reached anyone either.
                ->where(fn ($q) => self::whereReached($q))
                // Nor one still waiting in the queue or being handed over: with the queue worker stopped, a warning
                // queued days ago started the field countdown and the crew went to someone never warned. (Still
                // "reached" for not warning twice, in CustomerNotifications.)
                ->whereNotIn('status', [SmsMessage::QUEUED, SmsMessage::SENDING])), 'warned_at')
            // A warning that could never reach them (no mobile number, or one the network refuses for good): the
            // field countdown runs from that attempt, or such a customer never reached the field list.
            // (Counted like a warning sent: about this debt, since collections resumed, and still standing. From the
            // debt's start only, a payment reversed weeks later sent the crew out that morning with no new attempt.)
            ->selectSub($this->standingWarnings(self::whereUnreachable(DB::table('sms_messages')->selectRaw('MAX(created_at)')->whereColumn('customer_id', 'customers.id')
                // (Not a copy to the second phone: the warning is the text to the first, which the copy follows.)
                ->whereNull('copy_of_id')->where('kind', 'disconnection_warning'))), 'unreachable_at')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections')->whereColumn('customer_id', 'customers.id')->where('status', 'ACTIVE'))
            // Customers on an agreed payment plan or a collections hold are left alone on purpose.
            ->where(fn (Builder $q) => CollectionAgreementService::excludeProtected($q));
    }

    /** Statuses of a warning that can have reached the customer. */
    public const REACHED_STATUSES = [SmsMessage::QUEUED, SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED];

    /**
     * Texts that can have reached the customer: those statuses, and one sent before and parked again by a pause or
     * the daily limit after being sent again on purpose (it stopped counting and the field visit slipped).
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder<SmsMessage>  $query
     */
    public static function whereReached(Builder|\Illuminate\Database\Eloquent\Builder $query): void
    {
        // (A send the gateway took, sent_at set; not one that failed and was parked, which reached nobody.)
        // (Nor a failed re-send of one the gateway had taken, when the failure is worth retrying, such as no credit; a
        // delivery report saying it was not delivered, such as a phone that was off, or a number refused for good,
        // counts as unreachable instead: the crew is told to say it in person, and a corrected phone is warned.)
        $query->where(fn ($q) => $q->whereIn('status', self::REACHED_STATUSES)->orWhere(fn ($q) => $q->where('status', SmsMessage::PAUSED)->whereNotNull('sent_at'))
            ->orWhere(fn ($q) => Messenger::whereMaybeReachedFailure($q)));
    }

    /**
     * Warnings that could never reach the customer: no mobile number, or a number the network refuses for good.
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  T  $query
     * @return T
     */
    public static function whereUnreachable($query)
    {
        return $query->where(fn ($q) => $q->where(fn ($q) => $q->where('status', SmsMessage::SKIPPED)->where('skip_reason', SkipReason::NoPhone->value))
            // Failed and not worth sending again: refused for good, or taken and not delivered (phone off, dead
            // SIM). Counting neither, a phone that was off got the warning every day and never reached the field list.
            ->orWhere(fn ($q) => $q->where('status', SmsMessage::FAILED)->whereNot(fn ($q) => Messenger::whereRetryableFailure($q))));
    }

    /** Warnings that count for the debt in the outer query (o.since): about it, since collections resumed, still standing. */
    private function standingWarnings(Builder $query): Builder
    {
        return $query
                // Sent once this debt was itself due for disconnection: a warning about an earlier debt, paid
                // since, counted for the next one and the customer went on the field list unwarned about it.
                // (from business-day midnight of the day it became due: a warning sent the day before, about a debt
                // one day older that was then paid, counted for this one and the field job said "warned")
            ->whereRaw("created_at >= ((o.since + ?::int)::timestamp AT TIME ZONE ?) AT TIME ZONE current_setting('TimeZone')",
                [(int) config('billing.collections.disconnect_after_days', 30), BusinessDate::timezone()])
                // ... and after any plan or hold that paused collections ended (a warning from before a plan that then
                // broke sent the crew out the morning it broke, with no new text).
            ->whereRaw('('.self::RESUMED_SQL.' IS NULL OR sms_messages.created_at >= '.self::RESUMED_SQL.')', [...self::resumedBindings(), ...self::resumedBindings()])
                // ... and still standing: one from weeks ago (paid, then the payment reversed five weeks later) sent
                // the crew out that morning with no new text.
            ->where('created_at', '>=', self::standingSince());
    }

    /**
     * When collections last resumed for customers.id: a broken or cancelled plan ended, or a hold ran out or was lifted.
     * Takes resumedBindings(): a hold ends at business-day midnight (it counted from UTC midnight, three hours
     * late, and a warning sent in between never counted), and today's date on the app clock, not the database's.
     */
    public const RESUMED_SQL = "(SELECT MAX(r) FROM (SELECT pa.ended_at AS r FROM payment_arrangements pa WHERE pa.customer_id = customers.id AND pa.status IN ('BROKEN', 'CANCELLED', 'COMPLETED') "
        ."UNION ALL SELECT COALESCE(ch.released_at, ((ch.until + 1)::timestamp AT TIME ZONE ?) AT TIME ZONE current_setting('TimeZone')) FROM collection_holds ch WHERE ch.customer_id = customers.id AND (ch.released_at IS NOT NULL OR ch.until < ?::date) "
        // (A confirmed reconnection too: reconnected with water still owed, the customer went back on the field list the
        // next morning on a warning from before the disconnection, with no new text or countdown.)
        ."UNION ALL SELECT rr.confirmed_at FROM reconnection_requests rr WHERE rr.customer_id = customers.id AND rr.status = 'CONFIRMED' AND rr.confirmed_at IS NOT NULL) resumed)";

    /**
     * Bindings for RESUMED_SQL: the business time zone (hold ends) and today's business date.
     *
     * @return array{0: string, 1: string}
     */
    public static function resumedBindings(): array
    {
        return [BusinessDate::timezone(), BusinessDate::today()->toDateString()];
    }

    /**
     * How many days a disconnection warning stands: the re-warn period, but never shorter than the field-list
     * delay (or a customer was warned again every 30 days and never reached a 45-day field list).
     */
    public static function warningLastsDays(): int
    {
        return max((int) config('billing.collections.rewarn_after_days', 30), (int) config('billing.collections.auto_field_after_days', 0) + 1);
    }

    /**
     * The earliest moment a warning still standing today was sent: from business-day midnight, the same for every
     * check of the day. Counted to the minute, the 09:00 sender still saw a 30-day-old warning as recent while the
     * 09:30 field list no longer did, and the customer went a day with no warning standing.
     */
    public static function standingSince(): CarbonImmutable
    {
        return BusinessDate::today()->subDays(self::warningLastsDays() - 1)->startOfDay()->setTimezone((string) config('app.timezone'));
    }

    /** The first moment a warning can be about a debt overdue since $since: business-day midnight once it is due for disconnection. */
    public static function warnableFrom(string $since): CarbonImmutable
    {
        return CarbonImmutable::parse($since, BusinessDate::timezone())->startOfDay()
            ->addDays((int) config('billing.collections.disconnect_after_days', 30))->setTimezone((string) config('app.timezone'));
    }

    /**
     * Customers kept out of collections by an active plan or hold, with why.
     *
     * @return Collection<int, \stdClass>
     */
    public function protectedCustomers(): Collection
    {
        $today = BusinessDate::today()->toDateString();

        return DB::table('customers')
            ->leftJoin('payment_arrangements as pa', fn ($join) => $join->on('pa.customer_id', '=', 'customers.id')->where('pa.status', 'ACTIVE'))
            ->leftJoin('collection_holds as ch', fn ($join) => $join->on('ch.customer_id', '=', 'customers.id')->whereNull('ch.released_at')->where('ch.until', '>=', $today))
            ->where(fn (Builder $q) => $q->whereNotNull('pa.id')->orWhereNotNull('ch.id'))
            ->select('customers.id', 'customers.name', 'customers.customer_number', 'pa.id as plan_id', 'pa.total_amount as plan_total', 'pa.created_at as plan_since', 'ch.until as hold_until', 'ch.reason as hold_reason')
            ->orderBy('customers.name')->get();
    }

    /**
     * Most overdue first. With $notSentOnly, only those not yet on the field job list.
     *
     * @return LengthAwarePaginator<int, object>
     */
    public function paginate(int $perPage = 25, string $pageName = 'duePage', bool $notSentOnly = false, bool $whoToCallFirst = false): LengthAwarePaginator
    {
        return DB::query()->fromSub($this->dueForDisconnection(), 'due')
            ->when($notSentOnly, fn (Builder $q) => $this->whereNotSent($q))
            // Who to call first (collection_priorities, each morning), with the reasons; the same people, in that order.
            ->when($whoToCallFirst, fn (Builder $q) => $q->leftJoin('collection_priorities as cp', 'cp.customer_id', '=', 'due.id')
                ->select('due.*', 'cp.score as priority_score', 'cp.reasons as priority_reasons')->orderByRaw('cp.score DESC NULLS LAST'))
            ->orderByDesc('overdue')->orderBy('due.id')->paginate($perPage, pageName: $pageName);
    }

    /** Whether who-to-call-first has been worked out (collections:prioritise), so the page can offer it. */
    public function hasPriorities(): bool
    {
        return DB::table('collection_priorities')->exists();
    }

    /**
     * The connections of the due list in its order (most overdue first), for working through it one by
     * one or selecting them all.
     *
     * @return list<int>
     */
    public function queue(bool $notSentOnly = false, int $limit = 500): array
    {
        return array_values(DB::query()->fromSub($this->dueForDisconnection(), 'due')
            ->when($notSentOnly, fn (Builder $q) => $this->whereNotSent($q))
            ->whereNotNull('connection_id')->orderByDesc('overdue')->orderBy('id')->limit($limit)
            ->pluck('connection_id')->map(fn ($id) => (int) $id)->all());
    }

    /** Whether a customer currently meets the disconnection rule (and is not on a plan or hold). */
    public function isDue(int $customerId): bool
    {
        return DB::query()->fromSub($this->dueForDisconnection([$customerId]), 'due')->where('id', $customerId)->exists();
    }

    /**
     * Close the disconnection jobs raised by collections for customers who no longer qualify (paid up,
     * on a payment plan or a hold), so the field list never sends a crew to someone who has paid.
     * Returns how many were closed.
     */
    public function cancelStaleDisconnectionJobs(?int $customerId = null): int
    {
        $jobs = WorkOrder::query()->open()->where('type', 'DISCONNECTION')->where('source', 'like', 'disconnection:%')
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))->get();
        if ($jobs->isEmpty()) {
            return 0;
        }
        $due = DB::query()->fromSub($this->dueForDisconnection($customerId === null ? null : [$customerId]), 'due')->whereIn('id', $jobs->pluck('customer_id')->filter()->unique())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $closed = 0;
        foreach ($jobs as $job) {
            if ($job->customer_id !== null && ! in_array((int) $job->customer_id, $due, true)) {
                $job->update(['status' => 'CANCELLED', 'outcome' => 'No longer due for disconnection (paid, on a payment plan or on hold).', 'completed_at' => now()]);
                ActivityLog::record('cancelled', $job, [], $job->number().' cancelled automatically: no longer due for disconnection');
                $closed++;
            }
        }

        return $closed;
    }

    /** Customers due for disconnection with no open disconnection job yet. */
    public function unsentCount(): int
    {
        return $this->whereNotSent(DB::query()->fromSub($this->dueForDisconnection(), 'due'))->count();
    }

    /**
     * The most overdue customers not yet on the field list, for the dashboard.
     *
     * @return Collection<int, \stdClass>
     */
    public function unsent(int $limit = 10): Collection
    {
        return $this->whereNotSent(DB::query()->fromSub($this->dueForDisconnection(), 'due'))
            ->orderByDesc('overdue')->orderBy('id')->limit($limit)->get();
    }

    /**
     * How many are due and not yet on the field list, and the most overdue of them, in one query (the count is
     * a window over all of them, taken before the limit).
     *
     * @return array{0: int, 1: Collection<int, \stdClass>}
     */
    public function unsentWithCount(int $limit = 10): array
    {
        $rows = $this->whereNotSent(DB::query()->fromSub($this->dueForDisconnection(), 'due'))
            ->select('due.*')->selectRaw('COUNT(*) OVER () AS unsent_total')
            ->orderByDesc('overdue')->orderBy('id')->limit($limit)->get();
        $total = (int) ($rows->first()->unsent_total ?? 0);
        $rows->each(function (\stdClass $row): void {
            unset($row->unsent_total);
        });

        return [$total, $rows];
    }

    private function whereNotSent(Builder $query): Builder
    {
        return $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('work_orders as w')
            ->whereColumn('w.connection_id', 'due.connection_id')->where('w.type', 'DISCONNECTION')->whereIn('w.status', ['OPEN', 'IN_PROGRESS']));
    }

    /**
     * Unpaid bills overdue by the reminder period that have not been reminded yet.
     *
     * @return Collection<int, \stdClass>
     */
    public function dueForReminder(): Collection
    {
        $cutoff = BusinessDate::today()->subDays((int) config('billing.collections.reminder_after_days', 7));
        $oldest = $cutoff->subDays((int) config('billing.collections.reminder_window_days', 30))->toDateString();
        $cutoff = $cutoff->toDateString();

        return DB::table('bills as b')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers', 'customers.id', '=', 'c.customer_id')
            ->where('customers.status', 'ACTIVE')
            // Only while the water is on: "pay to avoid disconnection" went to a customer already cut off.
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('connections as on_c')->whereColumn('on_c.customer_id', 'customers.id')->where('on_c.status', 'ACTIVE'))
            ->where(fn (Builder $q) => CollectionAgreementService::excludeProtected($q))
            // Nobody is reminded who owes nothing overdue: credit adjustments do not settle bills, so a written-off
            // or credit-covered bill still looks unpaid. Capped at overdue water arrears (bills not yet due excluded).
            ->joinSub(app(AccountService::class)->overdueWaterArrearsQuery(array_map('intval', DB::table('bills as cb')->join('connections as cc', 'cc.id', '=', 'cb.connection_id')
                ->whereIn('cb.status', Bill::OPEN_STATUSES)->where('cb.due_date', '<=', $cutoff)->where('cb.due_date', '>', $oldest)->distinct()->pluck('cc.customer_id')->all())), 'bal', 'bal.customer_id', '=', 'customers.id')
            // And not for a few shillings left over (a text once threatened disconnection over KES 0.51).
            ->where('bal.arrears', '>=', (string) config('billing.collections.reminder_min_amount', '100.00'))
            ->whereIn('b.status', Bill::OPEN_STATUSES)->where('b.due_date', '<=', $cutoff)->where('b.due_date', '>', $oldest)
            ->whereRaw('LEAST(b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0), bal.arrears) >= ?',
                [(string) config('billing.collections.reminder_min_amount', '100.00')])
            // One reminder per bill, but one that never reached the customer (only logged before texts went live,
            // or failed) is tried again (Messenger::queue).
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('sms_messages as m')
                ->where('m.kind', 'overdue_reminder')->where('m.subject_type', 'bill')->whereColumn('m.subject_id', 'b.id')
                // Same as Messenger::queue's retry: also skipped for no phone, or as out of date while paused.
                // (A failure worth retrying only: not a phone that was off, which got the reminder every day.)
                ->where('m.status', '!=', SmsMessage::LOGGED)->whereNot(fn (Builder $q) => Messenger::whereRetryableUnreached($q, 'm.'))
                // (... nor a failure on a number corrected since: the reminder goes to the new one)
                ->whereNot(fn (Builder $q) => $q->where('m.status', SmsMessage::FAILED)
                    ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(m.phone, ''), '[^0-9]', '', 'g'), 9) <> RIGHT(REGEXP_REPLACE(COALESCE(customers.phone, ''), '[^0-9]', '', 'g'), 9)"))
                // (... nor one skipped for a reason that no longer holds: the same rule as Messenger::queue's retry.)
                ->whereNot(fn (Builder $q) => $q->where('m.status', SmsMessage::SKIPPED)->whereIn('m.skip_reason', SkipReason::retryableValues())))
            ->select('b.id')
            // Never ask for more than the customer owes overall (credit adjustments do not settle bills).
            ->selectRaw('LEAST(b.total_charges - COALESCE((SELECT SUM(a.amount) FROM payment_allocations a WHERE a.bill_id = b.id), 0), bal.arrears) AS outstanding')
            ->orderBy('b.id')->get();
    }
}

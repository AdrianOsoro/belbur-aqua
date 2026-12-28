<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Enums\BillStatus;
use App\Models\CollectionHold;
use App\Models\Customer;
use App\Models\PaymentArrangement;
use App\Models\PaymentArrangementInstalment;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Sms\PhoneNumber;
use App\Sms\SkipReason;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payment plans and collection holds: the two ways a customer is kept out of reminders and the
 * disconnection list on purpose.
 *
 * A plan's instalments are on top of new bills. It stays on track while the customer's payments since
 * the plan was agreed cover every instalment due (allowing GRACE_DAYS) plus every bill issued since and
 * already due. It is COMPLETED once those payments cover all instalments and the new bills issued so far,
 * and BROKEN when they fall short.
 */
class CollectionAgreementService
{
    public const GRACE_DAYS = 3;

    public const MAX_INSTALMENTS = 24;

    /** The furthest ahead a plan's first instalment can be, as for a hold. */
    public const MAX_FIRST_DUE_DAYS = 90;

    /**
     * Agree a plan of equal instalments (the last one takes the rounding).
     */
    public function createPlan(Customer $customer, string $total, int $count, CarbonInterface $firstDue, string $frequency, User $actor, ?string $notes = null, bool $notify = true): PaymentArrangement
    {
        if (preg_match('/\.\d{3,}\s*\z/', trim($total)) === 1) {
            throw ValidationException::withMessages(['planTotal' => 'Enter the amount in shillings and cents (at most 2 decimals).']);
        }
        try {
            $total = Decimal::nonNegative($total, 2);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['planTotal' => 'Enter the amount the plan clears.']);
        }
        if (Decimal::compare($total, '0') <= 0) {
            throw ValidationException::withMessages(['planTotal' => 'The plan must clear more than zero.']);
        }
        if ($count < 1 || $count > self::MAX_INSTALMENTS) {
            throw ValidationException::withMessages(['planCount' => 'Choose between 1 and '.self::MAX_INSTALMENTS.' instalments.']);
        }
        if (! in_array($frequency, ['WEEKLY', 'FORTNIGHTLY', 'MONTHLY'], true)) {
            throw ValidationException::withMessages(['planFrequency' => 'Choose how often the customer pays.']);
        }
        $firstDue = CarbonImmutable::parse($firstDue->toDateString());
        if ($firstDue->toDateString() < BusinessDate::today()->toDateString()) {
            throw ValidationException::withMessages(['planFirstDue' => 'The first instalment cannot be in the past.']);
        }
        // (Nor far ahead: a year typed wrong paused reminders and disconnection for centuries. Capped as a hold is.)
        if ($firstDue->toDateString() > BusinessDate::today()->addDays(self::MAX_FIRST_DUE_DAYS)->toDateString()) {
            throw ValidationException::withMessages(['planFirstDue' => 'The first instalment must be within '.self::MAX_FIRST_DUE_DAYS.' days.']);
        }

        $plan = DB::transaction(function () use ($customer, $total, $count, $firstDue, $frequency, $actor, $notes) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            if ($customer->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['planTotal' => 'Plans are for active customers.']);
            }
            if (PaymentArrangement::query()->where('customer_id', $customer->id)->where('status', PaymentArrangement::ACTIVE)->exists()) {
                throw ValidationException::withMessages(['planTotal' => 'This customer already has an active payment plan. End it before agreeing a new one.']);
            }
            // Never for more than the customer owes (a plan of KES 5,000 on a settled account was agreed and texted).
            $owed = app(AccountService::class)->accountBalance($customer);
            if (Decimal::compare($owed, '0') <= 0) {
                throw ValidationException::withMessages(['planTotal' => 'This customer owes nothing: there is nothing to put on a plan.']);
            }
            if (Decimal::compare($total, $owed) > 0) {
                throw ValidationException::withMessages(['planTotal' => 'The customer owes KES '.Decimal::format($owed).': the plan cannot be for more than that.']);
            }
            $plan = PaymentArrangement::query()->create([
                'customer_id' => $customer->id, 'total_amount' => $total, 'status' => PaymentArrangement::ACTIVE,
                'notes' => filled($notes) ? trim((string) $notes) : null, 'created_by' => $actor->id,
            ]);
            $each = Decimal::normalize(bcdiv($total, (string) $count, 2));
            $remaining = $total;
            for ($i = 0; $i < $count; $i++) {
                $amount = $i === $count - 1 ? $remaining : $each;
                $remaining = Decimal::subtract($remaining, $amount);
                $plan->instalments()->create([
                    'sequence' => $i + 1,
                    'due_date' => (match ($frequency) {
                        'WEEKLY' => $firstDue->addWeeks($i),
                        'FORTNIGHTLY' => $firstDue->addWeeks($i * 2),
                        default => $firstDue->addMonthsNoOverflow($i),
                    })->toDateString(),
                    'amount' => $amount,
                ]);
            }
            ActivityLog::record('plan agreed', $customer, [], 'Payment plan agreed: KES '.Decimal::format($total).' in '.$count.' '.strtolower($frequency).' instalments');
            app(CollectionsWorklist::class)->cancelStaleDisconnectionJobs($customer->id);

            return $plan;
        });

        if ($notify) {
            app(CustomerNotifications::class)->arrangementAgreed($plan->load('instalments', 'customer'));
        }

        return $plan;
    }

    public function cancelPlan(PaymentArrangement $plan, User $actor, string $reason): PaymentArrangement
    {
        $reason = $this->reason($reason, 'endReason');

        return DB::transaction(function () use ($plan, $actor, $reason) {
            Customer::query()->lockForUpdate()->findOrFail($plan->customer_id);
            $actor = Staff::admin($actor);
            $plan = PaymentArrangement::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status !== PaymentArrangement::ACTIVE) {
                throw ValidationException::withMessages(['endReason' => 'This plan has already ended.']);
            }
            $plan->update(['status' => PaymentArrangement::CANCELLED, 'ended_at' => now(), 'ended_by' => $actor->id, 'end_reason' => $reason]);
            ActivityLog::record('plan cancelled', $plan->customer, [], 'Payment plan cancelled: '.$reason);

            return $plan;
        });
    }

    /** Days a payment reversed during a plan has to be made good, like a new bill's due days. */
    private const REVERSED_DUE_DAYS = 15;

    /**
     * Where a plan stands today.
     *
     * @return array{paid: string, expected: string, required: string, newBills: string, nextDue: ?PaymentArrangementInstalment, nextDueAmount: ?string, onTrack: bool, complete: bool, shortfall: string}
     */
    public function progress(PaymentArrangement $plan, ?CarbonInterface $on = null): array
    {
        $on = CarbonImmutable::parse(($on ?? BusinessDate::today())->toDateString());
        $graceCutoff = $on->subDays(self::GRACE_DAYS)->toDateString();
        $start = $plan->created_at->copy()->utc();

        // Paid after the plan was agreed, or recorded after it (the payment form keeps minutes only: a payment
        // entered a few seconds after agreeing was dated 10:00:00 and did not count). And not after the day
        // asked about (a review "as at 22 Nov" counted a payment of 25 Nov).
        $payments = DB::table('payments')->where('customer_id', $plan->customer_id)->whereNull('reversed_at')
            // (Recorded since: one recorded before the plan with a later time that day was in the balance the plan was
            // set from, and counted again it closed the plan "Paid in full" with money still owed.)
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('paid_at', '<', BusinessDate::instant(CarbonImmutable::parse($on->toDateString(), BusinessDate::timezone())->addDay()));
        // A water plan is kept with money for water: what went to a reconnection or new-service fee does not
        // count (a 3,000 new-service fee once "completed" a 3,000 water plan).
        $toFees = (string) DB::table('payment_allocations')->whereIn('payment_id', (clone $payments)->select('id'))
            // (Not a waived fee: that money is the customer's again, credit for water.)
            // (Only a fee charged since the plan: one owed when it was agreed is in the plan's total, and money paid on
            // it broke a plan the customer was keeping.)
            ->where(fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('reconnection_requests as rr')->whereColumn('rr.id', 'payment_allocations.reconnection_request_id')
                ->where('rr.created_at', '>=', $start->format('Y-m-d H:i:s')))
                ->orWhere(fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('service_fees as sf')->whereColumn('sf.id', 'payment_allocations.service_fee_id')
                    ->where('sf.created_at', '>=', $start->format('Y-m-d H:i:s')))
                    ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments w WHERE w.waives_service_fee_id = payment_allocations.service_fee_id)')))->sum('amount');
        $paid = Decimal::subtract(Decimal::normalize((string) (clone $payments)->sum('amount')), Decimal::normalize($toFees));
        // Less money refunded since: it went back to the customer (counted, a plan closed "Paid in full" with money owed).
        $paid = Decimal::subtract($paid, Decimal::normalize((string) DB::table('account_adjustments')->where('customer_id', $plan->customer_id)
            ->where('category', 'REFUND')->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments u WHERE u.undoes_adjustment_id = account_adjustments.id)')->sum('amount')));
        // Money from before the plan reversed since (a cheque that bounced, moved to its real owner, or moved away to
        // come back as a new row) is new debt the plan must cover, due after the grace days like a new bill: the
        // plan was set from a balance that counted it. (Taken off what was paid instead, a bounced cheque broke the
        // plan the next morning; not counted at all, money moved away and back closed a plan "Paid in full".)
        $reversedSince = DB::table('payments')->where('customer_id', $plan->customer_id)
            ->where('created_at', '<', $start->format('Y-m-d H:i:s'))
            ->whereNotNull('reversed_at')->where('reversed_at', '>=', $start->format('Y-m-d H:i:s'));
        // (Only its water part: what it had paid on a reconnection or new-service fee is fee debt, and money that
        // replaces it on the fee does not count as paid on the plan either, so a cheque made good on its own fee
        // broke the plan.)
        // (Due as a new bill would be, 15 days after the reversal, then the grace days: due after the grace days alone,
        // it broke the plan days before the first instalment the customer was told about.)
        $dueBefore = BusinessDate::instant(CarbonImmutable::parse($graceCutoff, BusinessDate::timezone())->subDays(self::REVERSED_DUE_DAYS)->addDay());
        $reversedTotal = '0.00';
        $reversedDue = '0.00';
        foreach ((clone $reversedSince)->get(['id', 'amount', 'reversed_at']) as $reversed) {
            $feePart = (string) DB::table('payment_allocation_adjustments as adj')->join('payment_allocations as pa', 'pa.id', '=', 'adj.payment_allocation_id')
                ->where('pa.payment_id', $reversed->id)->where('adj.created_at', '>=', $start->format('Y-m-d H:i:s'))
                // (Only a fee raised since the plan, as for money paid: money paid again on a fee from before the plan
                // counts as paid on the plan, so the reversed payment's part on it is new debt too; left out, the plan
                // closed "Paid in full" with water still owed.)
                // (Or a fee from before it waived or cancelled since: that handed the money back as water credit, and
                // the bounce only takes the credit away; counted as new debt too, a plan kept to the shilling broke.)
                ->where(fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('reconnection_requests as rr')->whereColumn('rr.id', 'pa.reconnection_request_id')
                    ->where(fn ($q) => $q->where('rr.created_at', '>=', $start->format('Y-m-d H:i:s'))->orWhere('rr.cancelled_at', '>=', $start->format('Y-m-d H:i:s'))))
                    ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('service_fees as sf')->whereColumn('sf.id', 'pa.service_fee_id')
                        ->where(fn ($q) => $q->where('sf.created_at', '>=', $start->format('Y-m-d H:i:s'))
                            ->orWhereRaw('EXISTS (SELECT 1 FROM account_adjustments w WHERE w.waives_service_fee_id = sf.id AND w.created_at >= ?)', [$start->format('Y-m-d H:i:s')])))
                    // (Likewise a hand debit from before it undone since: the undo credit gave the money back. Only one
                    // from before it: a debit typed since is new plan debt, so its undo takes that debt away instead.)
                    ->orWhereRaw('pa.account_adjustment_id IS NOT NULL AND EXISTS (SELECT 1 FROM account_adjustments d WHERE d.id = pa.account_adjustment_id AND d.created_at < ?)
                        AND EXISTS (SELECT 1 FROM account_adjustments u WHERE u.undoes_adjustment_id = pa.account_adjustment_id AND u.created_at >= ?)', [$start->format('Y-m-d H:i:s'), $start->format('Y-m-d H:i:s')]))
                ->sum(DB::raw('adj.previous_amount - adj.new_amount'));
            $water = Decimal::subtract((string) $reversed->amount, Decimal::normalize($feePart));
            $water = Decimal::compare($water, '0') > 0 ? $water : '0.00';
            $reversedTotal = Decimal::add($reversedTotal, $water);
            if ((string) $reversed->reversed_at < $dueBefore) {
                $reversedDue = Decimal::add($reversedDue, $water);
            }
        }
        $newBills = DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
            ->where('connections.customer_id', $plan->customer_id)->where('bills.status', '<>', BillStatus::Void->value)->where('bills.created_at', '>', $start);
        $newBillsTotal = (string) (clone $newBills)->sum('bills.total_charges');
        $newBillsDue = (string) (clone $newBills)->where('bills.due_date', '<=', $graceCutoff)->sum('bills.total_charges');
        $instalments = $plan->instalments()->get();
        $instalmentsDue = $instalments->filter(fn (PaymentArrangementInstalment $i) => $i->due_date->toDateString() <= $graceCutoff)
            ->reduce(fn (string $sum, PaymentArrangementInstalment $i) => Decimal::add($sum, (string) $i->amount), '0.00');

        // A hand debit typed since the plan is new debt as a bill is, due as a reversal is (not one undone since: the
        // undo took it away). Left out, money paid on it counted as paid on the plan, and the plan closed "Paid in
        // full" with water still owed.
        $newDebits = DB::table('account_adjustments as d')->where('d.customer_id', $plan->customer_id)->where('d.type', AdjustmentType::DebitAdjustment->value)->whereNull('d.category')
            ->where('d.created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments u WHERE u.undoes_adjustment_id = d.id)');
        $newBillsTotal = Decimal::add($newBillsTotal, Decimal::normalize((string) (clone $newDebits)->sum('d.amount')));
        $newBillsDue = Decimal::add($newBillsDue, Decimal::normalize((string) (clone $newDebits)->where('d.created_at', '<', $dueBefore)->sum('d.amount')));

        $newBillsDue = Decimal::add($newBillsDue, $reversedDue);
        $newBillsTotal = Decimal::add($newBillsTotal, $reversedTotal);
        $expected = Decimal::add($instalmentsDue, $newBillsDue);
        $required = Decimal::add((string) $plan->total_amount, $newBillsTotal);

        // What went to the plan's instalments: what was paid, less what new debt took. Not only the new debt already
        // due (subtracting debt not yet due made a paid instalment look unpaid, so the next was never reminded), but
        // also money already spent on new debt not yet due (a meter charge paid on the spot counted as instalment
        // money until it fell due: the instalments went unreminded, then the plan broke with no warning).
        // (The new debt already due, plus what was paid on new debt not due yet: they are different debts, so added,
        // not the larger of the two. Not money on a debit undone since: that debt is gone, the money is credit.)
        $paidOnNewNotDue = Decimal::normalize((string) DB::table('payment_allocations as pa')->whereIn('pa.payment_id', (clone $payments)->select('id'))
            ->where(fn ($q) => $q->whereExists(fn ($q) => $q->selectRaw('1')->from('bills as nb')->whereColumn('nb.id', 'pa.bill_id')->where('nb.created_at', '>', $start)
                ->where('nb.status', '<>', BillStatus::Void->value)->where('nb.due_date', '>', $graceCutoff))
                ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as nd')->whereColumn('nd.id', 'pa.account_adjustment_id')
                    ->where('nd.type', AdjustmentType::DebitAdjustment->value)->whereNull('nd.category')->where('nd.created_at', '>=', $start->format('Y-m-d H:i:s'))
                    ->where('nd.created_at', '>=', $dueBefore)
                    ->whereRaw('NOT EXISTS (SELECT 1 FROM account_adjustments u WHERE u.undoes_adjustment_id = nd.id)')))
            ->sum('pa.amount'));
        $takenByNew = Decimal::add($newBillsDue, $paidOnNewNotDue);
        $covered = Decimal::subtract($paid, $takenByNew);
        $shortfall = Decimal::subtract($instalmentsDue, $covered);
        // And never behind by more than is owed beyond what is not due yet: debt written off or credited back since
        // (a new bill or charge forgiven, a mistaken credit corrected with a debit) broke a plan kept to the shilling.
        // (Less what is already paid on new debt not due yet: counted as still to come, it hid a missed instalment.)
        $notYetDue = Decimal::subtract(Decimal::subtract($required, $expected), $paidOnNewNotDue);
        $owedNow = Decimal::subtract(app(AccountService::class)->accountBalance($plan->customer), $notYetDue);
        if (Decimal::compare($owedNow, $shortfall) < 0) {
            $shortfall = $owedNow;
        }
        $running = '0.00';
        $next = null;
        $nextAmount = null;
        foreach ($instalments as $instalment) {
            $running = Decimal::add($running, (string) $instalment->amount);
            if (Decimal::compare($covered, $running) < 0) {
                $next = $instalment;
                // What is still to pay on it: part of it may be paid already.
                $left = Decimal::subtract($running, $covered);
                $nextAmount = Decimal::compare($left, (string) $instalment->amount) < 0 ? $left : Decimal::normalize((string) $instalment->amount);
                break;
            }
        }

        return [
            'paid' => Decimal::normalize($paid),
            'expected' => $expected,
            'required' => $required,
            'newBills' => Decimal::normalize($newBillsTotal),
            'nextDue' => $next,
            'nextDueAmount' => $nextAmount,
            'onTrack' => Decimal::compare($shortfall, '0') <= 0,
            'complete' => Decimal::compare($paid, $required) >= 0,
            'shortfall' => Decimal::compare($shortfall, '0') > 0 ? $shortfall : '0.00',
        ];
    }

    /**
     * Mark plans completed or broken. Run daily before the collection texts.
     *
     * @return array{completed: int, broken: int}
     */
    public function reviewAll(?CarbonInterface $on = null): array
    {
        $result = ['completed' => 0, 'broken' => 0];
        PaymentArrangement::query()->where('status', PaymentArrangement::ACTIVE)->orderBy('id')
            ->each(function (PaymentArrangement $plan) use ($on, &$result) {
                $outcome = $this->review($plan, $on);
                if ($outcome !== null) {
                    $result[$outcome]++;
                }
            });

        return $result;
    }

    /** @return 'completed'|'broken'|null */
    public function review(PaymentArrangement $plan, ?CarbonInterface $on = null): ?string
    {
        return DB::transaction(function () use ($plan, $on) {
            // The customer first, as payments do: one being saved now is counted, not missed.
            Customer::query()->whereKey($plan->customer_id)->lockForUpdate()->firstOrFail();
            $plan = PaymentArrangement::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status !== PaymentArrangement::ACTIVE) {
                return null;
            }
            $progress = $this->progress($plan, $on);
            // Nothing owed any more (written off, or cleared by a credit): the plan is done, not broken.
            $cleared = Decimal::compare(app(AccountService::class)->accountBalance($plan->customer), '0') <= 0;
            if ($progress['complete'] || $cleared) {
                $plan->update(['status' => PaymentArrangement::COMPLETED, 'ended_at' => now(), 'end_reason' => $progress['complete'] ? 'Paid in full' : 'Nothing owed any more']);
                ActivityLog::record('plan completed', $plan->customer, [], 'Payment plan completed');

                return 'completed';
            }
            if (! $progress['onTrack']) {
                $plan->update(['status' => PaymentArrangement::BROKEN, 'ended_at' => now(), 'end_reason' => 'Instalment missed: KES '.Decimal::format($progress['shortfall']).' behind']);
                ActivityLog::record('plan broken', $plan->customer, [], 'Payment plan broken: KES '.Decimal::format($progress['shortfall']).' behind');

                return 'broken';
            }

            return null;
        });
    }

    /** Text customers whose next instalment falls due in the next two days. Returns how many were texted. */
    public function remindUpcoming(?CarbonInterface $on = null): int
    {
        $on = CarbonImmutable::parse(($on ?? BusinessDate::today())->toDateString());
        $sent = 0;
        PaymentArrangement::query()->where('status', PaymentArrangement::ACTIVE)->with('customer')->orderBy('id')
            ->each(function (PaymentArrangement $plan) use ($on, &$sent) {
                // Nothing owed any more: no instalment to remind (it was asked for after a write-off).
                if (Decimal::compare(app(AccountService::class)->accountBalance($plan->customer), '0') <= 0) {
                    return;
                }
                $next = $this->progress($plan, $on)['nextDue'];
                // Reminded, unless that text never reached the customer (only logged in test week, or failed):
                // then it is tried again (Messenger::queue re-sends it), as other collections texts are.
                // (Logged ones only once texts are live: in test week it was logged again every day.)
                if ($next !== null && $next->reminded_at !== null && SmsMessage::query()->where('kind', 'instalment_reminder')->where('subject', 'instalment:'.$next->id)
                    ->where(fn ($q) => $q->where(fn ($q) => Messenger::whereRetryableUnreached($q))->when(Messenger::isLive(), fn ($q) => $q->orWhere('status', SmsMessage::LOGGED))
                        // (or failed on a number corrected since)
                        ->orWhere(fn ($q) => $q->where('status', SmsMessage::FAILED)->where('phone', '!=', (string) PhoneNumber::kenyan($plan->customer->phone)))
                        // (or skipped while instalment reminders were switched off, now on again)
                        ->orWhere(fn ($q) => $q->where('status', SmsMessage::SKIPPED)->where('skip_reason', SkipReason::KindSwitchedOff->value)))->exists()) {
                    $next->reminded_at = null;
                }
                if ($next === null || $next->reminded_at !== null) {
                    return;
                }
                $due = $next->due_date->toDateString();
                if ($due >= $on->toDateString() && $due <= $on->addDays(2)->toDateString()) {
                    // Marked as reminded only when a text is on its way: one skipped (no phone yet) is tried again
                    // on the next run, after the phone is corrected.
                    $message = app(CustomerNotifications::class)->instalmentReminder($plan->customer, $next);
                    if ($message !== null && $message->status !== SmsMessage::SKIPPED) {
                        $next->update(['reminded_at' => now()]);
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    public function hold(Customer $customer, CarbonInterface $until, string $reason, User $actor, int|false|null $seenHoldId = false): CollectionHold
    {
        $reason = $this->reason($reason, 'holdReason');
        $until = CarbonImmutable::parse($until->toDateString());
        $today = BusinessDate::today();
        if ($until->toDateString() < $today->toDateString()) {
            throw ValidationException::withMessages(['holdUntil' => 'The hold must last until today or later.']);
        }
        if ($until->toDateString() > $today->addDays(90)->toDateString()) {
            throw ValidationException::withMessages(['holdUntil' => 'Hold collections for at most 90 days at a time.']);
        }

        return DB::transaction(function () use ($customer, $until, $reason, $actor, $seenHoldId) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            // Not over a hold the form did not show (another admin's, put on since the page opened): a disputed
            // bill's hold was replaced by a shorter one from a stale form. A fresh page sees it and may change it.
            $current = $this->activeHolds()->with('creator:id,name')->where('customer_id', $customer->id)->latest('id')->first();
            if ($seenHoldId !== false && ($current?->id) !== $seenHoldId && $current !== null) {
                throw ValidationException::withMessages(['holdUntil' => ($current->creator !== null ? $current->creator->name : 'Another administrator').' put this customer on hold until '
                    .CarbonImmutable::parse((string) $current->until)->format('j M Y').' since you opened the page ("'.$current->reason.'"). Close this and look again, then change it if needed.']);
            }
            $this->activeHolds()->where('customer_id', $customer->id)->update(['released_at' => now(), 'released_by' => $actor->id, 'updated_at' => now()]);
            $hold = CollectionHold::query()->create(['customer_id' => $customer->id, 'until' => $until->toDateString(), 'reason' => $reason, 'created_by' => $actor->id]);
            ActivityLog::record('collections held', $customer, [], 'Collections on hold until '.$until->format('j M Y').': '.$reason);
            app(CollectionsWorklist::class)->cancelStaleDisconnectionJobs($customer->id);

            return $hold;
        });
    }

    /** @return bool whether it was lifted now (false: already lifted, or already ran out) */
    public function releaseHold(CollectionHold $hold, User $actor): bool
    {
        return DB::transaction(function () use ($hold, $actor) {
            $actor = Staff::admin($actor);
            $hold = CollectionHold::query()->lockForUpdate()->findOrFail($hold->id);
            // Not one that already ran out (a page opened before it ended): lifting it then counted as collections
            // resuming again, and the customer was warned a second time and the field visit put back a week.
            if ($hold->released_at === null && $hold->until->toDateString() >= BusinessDate::today()->toDateString()) {
                $hold->update(['released_at' => now(), 'released_by' => $actor->id]);
                ActivityLog::record('collections resumed', $hold->customer, [], 'Collections hold lifted');

                return true;
            }

            return false;
        });
    }

    /**
     * Holds still in force today.
     *
     * @return \Illuminate\Database\Eloquent\Builder<CollectionHold>
     */
    public function activeHolds(): \Illuminate\Database\Eloquent\Builder
    {
        return CollectionHold::query()->whereNull('released_at')->where('until', '>=', BusinessDate::today()->toDateString());
    }

    /**
     * Restrict a customers query (customers.id in scope) to those NOT on an active plan or hold.
     */
    public static function excludeProtected(Builder $query, string $customerIdColumn = 'customers.id'): Builder
    {
        $today = BusinessDate::today()->toDateString();

        return $query
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('payment_arrangements as pa')
                ->whereColumn('pa.customer_id', $customerIdColumn)->where('pa.status', PaymentArrangement::ACTIVE))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('collection_holds as ch')
                ->whereColumn('ch.customer_id', $customerIdColumn)->whereNull('ch.released_at')->where('ch.until', '>=', $today));
    }

    private function reason(string $reason, string $field): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([$field => 'Give a short reason (3 to 500 characters).']);
        }

        return $reason;
    }
}

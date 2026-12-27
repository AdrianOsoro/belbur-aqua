<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Kcb\SamePayment;
use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use App\Queries\CashUp;
use App\Queries\CollectionsWorklist;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ending an account's money: paying a customer's credit back to them, or writing off debt that will not
 * be collected. Both are ordinary adjustments (a debit for a refund, a credit for a write-off) marked with
 * a category so reports can show them, and neither can exceed what the balance allows.
 */
class AccountSettlementService
{
    public function __construct(private AccountAdjustmentService $adjustments, private AccountService $accounts) {}

    public function refundCredit(Customer $customer, string $amount, string $method, string $reference, string $reason, User $actor, ?string $operationKey = null): AccountAdjustment
    {
        $amount = $this->amount($amount);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the credit is refunded.']);
        }
        // A cash refund has no M-Pesa or bank reference: a receipt or voucher number if there is one.
        if (trim($reference) === '' && strtolower(trim($method)) !== 'cash') {
            throw ValidationException::withMessages(['reference' => 'Enter the M-Pesa or bank reference of the refund.']);
        }
        $reference = trim($reference) === '' ? 'Cash' : $reference;

        // The customer is locked before the credit is read, so two refunds at once cannot both pass.
        $refundMethod = match (strtolower(trim($method))) {
            'cash' => 'CASH', 'bank transfer', 'bank' => 'BANK', default => 'MPESA'
        };

        return DB::transaction(function () use ($customer, $amount, $method, $reference, $reason, $actor, $operationKey, $refundMethod) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            // A retry of a refund already made returns it (a full refund's retry was refused: no credit left).
            if (($done = $this->replayed($operationKey, $customer, 'REFUND', $amount, $refundMethod)) !== null) {
                return $done;
            }
            // Cash refunds come out of the drawer: one at a time with deposits, and never more than is in it.
            if ($refundMethod === 'CASH') {
                CashDepositService::lockCashbook();
                $inDrawer = app(CashUp::class)->lowestCashOnHandFrom(BusinessDate::today());
                if (Decimal::compare($amount, $inDrawer) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Only KES '.Decimal::format(Decimal::compare($inDrawer, '0') > 0 ? $inDrawer : '0.00').' cash is in the drawer (not yet banked). Refund by M-Pesa or bank instead.']);
                }
            }
            // Credit from an M-Pesa payment whose receipt M-Pesa reversed (or that was set aside) is not money held:
            // refunding it paid out money never received.
            // (Any method under a receipt code; and a receipt still in review, or matched to someone else, is not
            // settled money either: refunded before review, it went to the wrong person.)
            $doubtful = Payment::query()->where('customer_id', $customer->id)->whereNull('reversed_at')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('mpesa_transactions as t')->whereRaw('UPPER(TRIM(payments.transaction_reference)) IN (UPPER(TRIM(t.trans_id)), t.statement_code)')
                    // (Set aside counts for M-Pesa payments only: one set aside because a bank entry holds the code is
                    // the right end state for that bank money.)
                    ->where(fn ($q) => $q->whereNotNull('t.mpesa_reversed_at')
                        ->orWhere(fn ($q) => $q->where('payments.method', 'MPESA')->whereIn('t.status', [MpesaTransaction::IGNORED, MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::MATCHED]))))
                ->value('transaction_reference');
            // ... or from a receipt recorded for more than M-Pesa says it brought in (1,500 typed for 150).
            $doubtful ??= Payment::query()->where('customer_id', $customer->id)->whereNull('reversed_at')->where('method', 'MPESA')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('mpesa_transactions as t')->whereRaw('UPPER(TRIM(payments.transaction_reference)) IN (UPPER(TRIM(t.trans_id)), t.statement_code)')
                    ->whereRaw("t.amount < (SELECT COALESCE(SUM(p2.amount), 0) FROM payments p2 WHERE p2.method = 'MPESA' AND p2.reversed_at IS NULL AND UPPER(TRIM(p2.transaction_reference)) IN (UPPER(TRIM(t.trans_id)), t.statement_code))"))
                ->value('transaction_reference');
            if ($doubtful !== null) {
                // Said as it is (one in review was called "reversed by M-Pesa").
                $row = MpesaTransaction::query()->whereIn(DB::raw('UPPER(TRIM(trans_id))'), SamePayment::names((string) $doubtful))->orderByRaw('mpesa_reversed_at IS NULL')->orderByDesc('id')->first();
                $why = match (true) {
                    $row?->mpesa_reversed_at !== null => 'was reversed by M-Pesa',
                    $row?->status === MpesaTransaction::IGNORED => 'was set aside as not a customer payment',
                    in_array($row?->status, [MpesaTransaction::NEEDS_REVIEW, MpesaTransaction::MATCHED], true) => 'is still waiting on the M-Pesa page (in review, or matched to a customer)',
                    default => 'is recorded for more than M-Pesa received',
                };
                throw ValidationException::withMessages(['amount' => 'M-Pesa '.$doubtful.' on this account '.$why.'. Deal with it on the M-Pesa page first, then refund.']);
            }
            $credit = Decimal::multiply($this->accounts->accountBalance($customer), '-1', 2);
            if (Decimal::compare($amount, $credit) > 0) {
                throw ValidationException::withMessages(['amount' => 'The customer only has KES '.Decimal::format(Decimal::compare($credit, '0') > 0 ? $credit : '0.00').' in credit.']);
            }
            // Credit that only exists because debt was written off (and a charge was later cancelled or corrected
            // down) is not money received: never paid out. Money paid in after the write-off is, in full.
            $refundable = self::refundableCredit($customer, $credit);
            if (Decimal::compare($amount, $refundable) > 0) {
                throw ValidationException::withMessages(['amount' => 'Only KES '.Decimal::format($refundable).' of this customer\'s credit is money they paid. The rest came from debt written off and cannot be refunded.']);
            }

            return $this->adjustments->record($customer, AdjustmentType::DebitAdjustment->value, $amount, BusinessDate::today(), $actor,
                'Credit refunded by '.$method.': '.trim($reason), reference: trim($reference), operationKey: $operationKey, category: 'REFUND',
                refundMethod: $refundMethod);
        });
    }

    public function writeOff(Customer $customer, string $amount, string $reason, User $actor, ?string $operationKey = null): AccountAdjustment
    {
        $amount = $this->amount($amount);
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages(['reason' => 'Explain why this debt will not be collected (at least 10 characters).']);
        }

        return DB::transaction(function () use ($customer, $amount, $reason, $actor, $operationKey) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            // A retry (even after midnight, when "today" changed) returns the write-off already made.
            if (($done = $this->replayed($operationKey, $customer, 'WRITE_OFF', $amount)) !== null) {
                return $done;
            }
            $owed = $this->accounts->accountBalance($customer);
            if (Decimal::compare($amount, $owed) > 0) {
                throw ValidationException::withMessages(['amount' => 'The customer owes KES '.Decimal::format(Decimal::compare($owed, '0') > 0 ? $owed : '0.00').'; you cannot write off more.']);
            }
            $adjustment = $this->adjustments->record($customer, AdjustmentType::CreditAdjustment->value, $amount, BusinessDate::today(), $actor,
                'Written off: '.trim($reason), operationKey: $operationKey, category: 'WRITE_OFF');
            app(CollectionsWorklist::class)->cancelStaleDisconnectionJobs($customer->id);

            return $adjustment;
        });
    }

    /** Reference prefixes of a credit that cancels one charge exactly (refundableCredit leaves the pair out). */
    public const UNDO_PREFIX = 'UNDO-ADJ-';

    public const WAIVE_PREFIX = 'WAIVE-FEE-';

    /**
     * Why this debit cannot be undone (null: it can). Not one already cancelled another way: a credit of the same
     * amount typed since, or a write-off since (Undo then added credit never paid in, refundable as cash), and not a
     * go-live opening balance.
     */
    public static function cannotUndo(AccountAdjustment $debit): ?string
    {
        // (Checked first: one adopted at go-live may have become an opening balance, "not typed by hand" misled.)
        if (DB::table('cutover_events')->where('account_adjustment_id', $debit->id)->exists()) {
            return 'This debit is the customer\'s go-live opening balance: it cannot be undone here.';
        }
        if ($debit->type !== AdjustmentType::DebitAdjustment->value || $debit->category !== null) {
            return 'Only a debit typed by hand can be undone here.';
        }
        if (AccountAdjustment::query()->where('undoes_adjustment_id', $debit->id)->exists()) {
            return 'This debit was already undone.';
        }

        return self::alreadyCancelled($debit->customer_id, (string) $debit->amount, $debit->created_at, 'debit', 'account_adjustment_id', $debit->id);
    }

    /** Why this new-service fee cannot be waived (null: it can). */
    public static function cannotWaive(ServiceFee $fee): ?string
    {
        $connection = Connection::query()->find($fee->connection_id);
        if ($connection === null || $connection->status !== 'CLOSED' || $connection->meterInstallations()->exists()) {
            return 'Only the fee of an application closed before installation can be waived.';
        }
        if ($fee->isWaived()) {
            return 'This fee was already waived.';
        }

        return self::alreadyCancelled($connection->customer_id, Decimal::add((string) $fee->standard_fee, (string) $fee->piping_fee), $fee->created_at, 'fee', 'service_fee_id', $fee->id);
    }

    private static function alreadyCancelled(int $customerId, string $amount, mixed $since, string $what, string $allocationColumn, int $chargeId): ?string
    {
        $credits = AccountAdjustment::query()->where('customer_id', $customerId)->where('type', AdjustmentType::CreditAdjustment->value)->where('created_at', '>=', $since);
        // (Not a write-off made after it was paid in full: that write-off cannot have covered it, and the customer's
        // own money for it could otherwise never be given back.)
        $firstWriteOff = (clone $credits)->where('category', 'WRITE_OFF')->min('created_at');
        $paidBefore = $firstWriteOff === null ? '0' : (string) DB::table('payment_allocations')->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where("payment_allocations.{$allocationColumn}", $chargeId)->whereNull('payments.reversed_at')->where('payments.created_at', '<', $firstWriteOff)->sum('payment_allocations.amount');
        if ($firstWriteOff !== null && Decimal::compare(Decimal::normalize($paidBefore), $amount) < 0) {
            return 'Debt was written off since this '.$what.' was charged: it may already be cancelled. Correct it by hand if needed.';
        }

        return null;
    }

    /**
     * The credit typed by hand since the charge, for the same amount and not linked to anything, that the
     * administrator may say cancelled it ("Link" on the statement, never automatic: a goodwill credit of the same
     * amount was used up and the customer lost it). Not one dated in a closed month (its row went to the accountant).
     */
    public static function linkableCredit(int $customerId, string $amount, mixed $since): ?AccountAdjustment
    {
        return self::linkableCredits($customerId, $amount, $since)->first();
    }

    /**
     * Every such credit, oldest first: the right one may not be the oldest (a goodwill credit, then the real
     * correction). Not one typed after a write-off that followed the charge: it may correct written-off bills, and
     * linked it became refundable cash.
     *
     * @return Collection<int, AccountAdjustment>
     */
    public static function linkableCredits(int $customerId, string $amount, mixed $since): Collection
    {
        return AccountAdjustment::query()->where('customer_id', $customerId)->where('type', AdjustmentType::CreditAdjustment->value)->where('created_at', '>', $since)
            ->whereNull('category')->where('amount', $amount)
            ->whereNull('undoes_adjustment_id')->whereNull('waives_service_fee_id')
            ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cutover_events')->whereColumn('cutover_events.account_adjustment_id', 'account_adjustments.id'))
            ->whereNotIn(DB::raw("TO_CHAR(adjustment_date, 'YYYY-MM-01')"), DB::table('billing_periods')->where('status', 'CLOSED')->selectRaw("TO_CHAR(period, 'YYYY-MM-01')"))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as w')->where('w.customer_id', $customerId)->where('w.category', 'WRITE_OFF')
                // (In the same second counts as after: timestamps are to the second, and a correction typed with the
                // write-off was linked and its written-off debt refunded.)
                ->where('w.created_at', '>', $since)->whereColumn('w.created_at', '<=', 'account_adjustments.created_at'))
            ->orderBy('id')->get();
    }

    /** Link the chosen hand credit as the one cancelling this charge, keeping its own reference in the log. */
    /** @param  array{undoes_adjustment_id: int}|array{waives_service_fee_id: int}  $link  what the credit cancels */
    private function linkCredit(Customer $customer, int $creditId, string $amount, mixed $since, string $reference, string $what, array $link): AccountAdjustment
    {
        if ($customer->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['undo' => $customer->name.' is inactive: reactivate the customer first.']);
        }
        $credit = self::linkableCredits($customer->id, $amount, $since)->firstWhere('id', $creditId);
        if ($credit === null) {
            throw ValidationException::withMessages(['undo' => 'That credit cannot be linked to this charge (already linked, or not a credit of the same amount typed since it). Nothing was changed: look again.']);
        }
        $credit = AccountAdjustment::query()->lockForUpdate()->findOrFail($credit->id);
        $old = $credit->reference;
        // (Its own typed reference, a receipt or M-Pesa code, is kept in the reason, where the statement still shows it.)
        $credit->forceFill($link);
        $credit->update(['reference' => $reference] + (filled($old) ? ['reason' => mb_substr($credit->reason, 0, 1000 - mb_strlen(' (ref '.$old.')')).' (ref '.$old.')'] : []));
        ActivityLog::record('linked', $credit, ['reference' => [$old, $reference]], 'Credit ADJ-'.$credit->id.' linked as cancelling '.$what);

        return $credit;
    }

    /**
     * Cancel a debit typed by hand (by mistake) with a credit linked to it. A plain credit could not be told from
     * a correction of written-off debt, so after a write-off the customer's own money was refused for refund.
     */
    /** $linkCreditId: the administrator chose that credit (typed since) as the one that cancelled this debit. */
    public function undoAdjustment(AccountAdjustment $debit, string $reason, User $actor, ?int $linkCreditId = null): AccountAdjustment
    {
        return DB::transaction(function () use ($debit, $reason, $actor, $linkCreditId) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($debit->customer_id);
            $debit = AccountAdjustment::query()->lockForUpdate()->findOrFail($debit->id);
            if (($why = self::cannotUndo($debit)) !== null) {
                throw ValidationException::withMessages(['undo' => $why]);
            }
            if ($linkCreditId !== null) {
                return $this->linkCredit($customer, $linkCreditId, (string) $debit->amount, $debit->created_at, self::UNDO_PREFIX.$debit->id, 'ADJ-'.$debit->id,
                    ['undoes_adjustment_id' => $debit->id]);
            }
            $credit = $this->adjustments->record($customer, AdjustmentType::CreditAdjustment->value, (string) $debit->amount, BusinessDate::today(), $actor,
                'Undoes ADJ-'.$debit->id.': '.trim($reason), connection: $debit->connection, reference: self::UNDO_PREFIX.$debit->id);
            $credit->forceFill(['undoes_adjustment_id' => $debit->id])->save();

            return $credit;
        });
    }

    /**
     * Waive the new-service fee of an application closed before it was installed: a credit linked to the fee. (A
     * credit typed by hand was refused for refund after a write-off, as if it were written-off debt.)
     */
    public function waiveServiceFee(ServiceFee $fee, string $reason, User $actor, ?int $linkCreditId = null): AccountAdjustment
    {
        return DB::transaction(function () use ($fee, $reason, $actor, $linkCreditId) {
            $connection = Connection::query()->findOrFail($fee->connection_id);
            $customer = Customer::query()->lockForUpdate()->findOrFail($connection->customer_id);
            $fee = ServiceFee::query()->lockForUpdate()->findOrFail($fee->id);
            if (($why = self::cannotWaive($fee)) !== null) {
                throw ValidationException::withMessages(['waive' => $why]);
            }
            if ($linkCreditId !== null) {
                return $this->linkCredit($customer, $linkCreditId, Decimal::add((string) $fee->standard_fee, (string) $fee->piping_fee), $fee->created_at, self::WAIVE_PREFIX.$fee->id, 'SF-'.$fee->id,
                    ['waives_service_fee_id' => $fee->id]);
            }

            $credit = $this->adjustments->record($customer, AdjustmentType::CreditAdjustment->value, Decimal::add((string) $fee->standard_fee, (string) $fee->piping_fee), BusinessDate::today(), $actor,
                'New-service fee SF-'.$fee->id.' waived: '.trim($reason), connection: $connection, reference: self::WAIVE_PREFIX.$fee->id);
            $credit->forceFill(['waives_service_fee_id' => $fee->id])->save();

            return $credit;
        });
    }

    /**
     * The adjustment already made under this retry key, or null when there is none. The same key with a
     * different customer, kind, amount or refund method is refused rather than returning the wrong one.
     */
    private function replayed(?string $operationKey, Customer $customer, string $category, string $amount, ?string $refundMethod = null): ?AccountAdjustment
    {
        if ($operationKey === null) {
            return null;
        }
        $existing = AccountAdjustment::query()->where('operation_key', $operationKey)->first();
        if ($existing === null) {
            return null;
        }
        if ($existing->customer_id !== $customer->id || $existing->category !== $category || Decimal::compare((string) $existing->amount, $amount) !== 0
            || ($refundMethod !== null && $existing->refund_method !== $refundMethod)) {
            throw ValidationException::withMessages(['amount' => 'This request was already used for a different adjustment. Refresh the page and try again.']);
        }

        return $existing;
    }

    /**
     * The part of a customer's credit that is money they paid: all of it with no write-off; after a write-off,
     * the credit beyond the amount written off, or (if more) what they have paid since the last write-off less
     * what has gone out since (refunds, new charges).
     */
    public static function refundableCredit(Customer $customer, string $credit): string
    {
        if (Decimal::compare($credit, '0') <= 0) {
            return '0.00';
        }
        $writeOffs = AccountAdjustment::query()->where('customer_id', $customer->id)->where('category', 'WRITE_OFF');
        $writtenOff = Decimal::normalize((string) (clone $writeOffs)->sum('amount'));
        if (Decimal::compare($writtenOff, '0') <= 0) {
            return $credit;
        }
        $lastWriteOff = (clone $writeOffs)->max('created_at');
        // (From the second of the write-off: timestamps are to the second, and a payment in that second was
        // treated as written-off money.)
        $paidSince = Decimal::normalize((string) Payment::query()->where('customer_id', $customer->id)->whereNull('reversed_at')->where('created_at', '>=', $lastWriteOff)->sum('amount'));
        // A payment from before the write-off, corrected since (reversed and recorded again, moved away and
        // back, an M-Pesa receipt reversed and assigned again), comes back as a new row dated now. That money
        // was already counted before the write-off: without this the written-off debt became refundable.
        // (Reversed after any write-off that followed it: reversed between two write-offs, the second forgiving it,
        // and recorded again after, the forgiven debt was refundable.)
        // (Reversed after any write-off that followed it. Whether it came back as a new row cannot be told: recorded
        // again at another amount, or split, the forgiven debt was paid out as cash. On the safe side, a cheque that
        // simply bounced between two write-offs holds back that much of the customer's later money.)
        $paidSince = Decimal::subtract($paidSince, Decimal::normalize((string) Payment::query()->where('customer_id', $customer->id)
            ->where('created_at', '<', $lastWriteOff)->whereNotNull('reversed_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as w')->where('w.customer_id', $customer->id)->where('w.category', 'WRITE_OFF')
                ->whereColumn('w.created_at', '>', 'payments.created_at')->whereColumn('payments.reversed_at', '>=', 'w.created_at'))->sum('amount')));
        // ... less what has gone out of it since: refunds and other debits, new bills and fees. Without this a
        // payment refunded once counted again, and the written-off debt was paid out as cash.
        $chargedSince = Decimal::add(Decimal::add(
            Decimal::normalize((string) AccountAdjustment::query()->where('customer_id', $customer->id)->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value])->where('created_at', '>=', $lastWriteOff)->sum('amount')),
            Decimal::normalize((string) DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')->where('connections.customer_id', $customer->id)->where('bills.created_at', '>=', $lastWriteOff)->sum('bills.total_charges'))),
            Decimal::add(
                Decimal::normalize((string) DB::table('reconnection_requests')->where('customer_id', $customer->id)->where('created_at', '>=', $lastWriteOff)->sum('fee_amount')),
                Decimal::normalize((string) DB::table('service_fees')->join('connections', 'connections.id', '=', 'service_fees.connection_id')->where('connections.customer_id', $customer->id)
                    ->where('service_fees.created_at', '>=', $lastWriteOff)->sum(DB::raw('service_fees.standard_fee + service_fees.piping_fee')))));
        // ... but not a charge since cancelled exactly: a hand debit undone, or a closed application's fee waived (a
        // linked credit, never a credit that could be a correction of written-off debt).
        $cancelledSince = Decimal::add(
            Decimal::normalize((string) AccountAdjustment::query()->from('account_adjustments as u')->where('u.customer_id', $customer->id)->where('u.type', AdjustmentType::CreditAdjustment->value)
                ->join('account_adjustments as d', 'd.id', '=', 'u.undoes_adjustment_id')
                ->where('d.customer_id', $customer->id)->where('d.created_at', '>=', $lastWriteOff)->sum('u.amount')),
            Decimal::normalize((string) AccountAdjustment::query()->from('account_adjustments as w')->where('w.customer_id', $customer->id)->where('w.type', AdjustmentType::CreditAdjustment->value)
                ->join('service_fees as f', 'f.id', '=', 'w.waives_service_fee_id')
                ->where('f.created_at', '>=', $lastWriteOff)->sum('w.amount')));
        $chargedSince = Decimal::subtract($chargedSince, $cancelledSince);
        $paidSince = Decimal::subtract($paidSince, $chargedSince);
        // ... plus what the customer had paid on a charge from before the write-off that was waived or undone since:
        // that money is given back to them (a fee paid in full, then waived after a write-off of water, was refused).
        $returned = Decimal::add(
            Decimal::normalize((string) DB::table('account_adjustments as w')->where('w.customer_id', $customer->id)->where('w.created_at', '>=', $lastWriteOff)
                ->join('service_fees as f', 'f.id', '=', 'w.waives_service_fee_id')->where('f.created_at', '<', $lastWriteOff)
                ->sum(DB::raw('LEAST(w.amount, (SELECT COALESCE(SUM(pa.amount), 0) FROM payment_allocations pa JOIN payments p ON p.id = pa.payment_id WHERE p.reversed_at IS NULL AND pa.service_fee_id = f.id))'))),
            Decimal::normalize((string) DB::table('account_adjustments as u')->where('u.customer_id', $customer->id)->where('u.created_at', '>=', $lastWriteOff)
                ->join('account_adjustments as d', 'd.id', '=', 'u.undoes_adjustment_id')->where('d.created_at', '<', $lastWriteOff)
                ->sum(DB::raw('LEAST(u.amount, (SELECT COALESCE(SUM(pa.amount), 0) FROM payment_allocations pa JOIN payments p ON p.id = pa.payment_id WHERE p.reversed_at IS NULL AND pa.account_adjustment_id = d.id))'))));
        $paidSince = Decimal::add($paidSince, $returned);
        $beyond = Decimal::subtract($credit, $writtenOff);
        $refundable = Decimal::compare($beyond, $paidSince) > 0 ? $beyond : $paidSince;
        if (Decimal::compare($refundable, '0') < 0) {
            return '0.00';
        }

        return Decimal::compare($refundable, $credit) > 0 ? $credit : $refundable;
    }

    private function amount(string $amount): string
    {
        // Cents only: 100.005 was rounded quietly.
        if (preg_match('/\.\d{3,}\s*\z/', trim($amount)) === 1) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount in shillings and cents (at most 2 decimals).']);
        }
        try {
            $amount = Decimal::nonNegative(trim($amount), 2);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
        }
        if (Decimal::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        return $amount;
    }
}

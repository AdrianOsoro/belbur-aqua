<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAllocationAdjustment;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Support\ActivityLog;
use App\Support\Decimal;
use App\Support\Staff;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Undoes a payment recorded by mistake, without deleting it.
 *
 * Reverse: the payment stays on the account for the audit trail, its allocations are released to
 * zero (each with an allocation-adjustment row saying why), the charges it paid reopen, and it stops
 * counting towards balances, credit and collections. The statement shows it as received and then
 * reversed. Any other credit the customer holds is then applied, oldest charge first.
 *
 * Transfer: the same reversal, plus a new payment with the same amount, method, reference and date on
 * the right customer, applied oldest charge first; the two are linked both ways.
 */
class PaymentReversalService
{
    public const MIN_REASON = 5;

    public function __construct(private PaymentService $payments) {}

    public function reverse(Payment $payment, User $actor, string $reason): Payment
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($payment, $actor, $reason) {
            // One share of a split M-Pesa receipt cannot be undone alone: its money would vanish, or the whole
            // receipt would reopen while the other shares stay recorded. The whole split is reversed and the
            // receipt goes back to review to be split again (the reversal dialog says so first).
            // The receipt before customers, the one lock order of every payment path.
            $this->payments->lockReference(Payment::query()->whereKey($payment->id)->value('transaction_reference'));
            $shares = $this->splitShares($payment);
            $customers = Customer::query()->whereIn('id', $shares->pluck('customer_id')->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = Staff::admin($actor);
            $reversed = null;
            foreach ($shares as $share) {
                $customer = $customers->get($share->customer_id) ?? throw ValidationException::withMessages(['payment' => 'The payment no longer exists.']);
                $shareReason = $shares->count() > 1 && $share->id !== $payment->id
                    ? 'Part of M-Pesa '.$share->transaction_reference.' reversed with '.$payment->payment_number.': '.$reason : $reason;
                $released = $this->release($share, $customer, $actor, $shareReason);
                $this->returnToMpesaReview($released, $shareReason);
                filled($released->transaction_reference) && MpesaPayments::recheckRecorded((string) $released->transaction_reference, $shareReason);
                $this->payments->reallocateOldestFirst($customer, $actor, 'payment '.$released->payment_number.' was reversed');
                // An early payment discount this payment earned goes with it, if its bill is no longer paid in full.
                app(EarlyPaymentDiscounts::class)->withdrawFor($share, $actor, 'payment '.$released->payment_number.' was reversed');
                app(ReconnectionService::class)->withdrawIneligibleApprovals($customer, $actor, 'payment '.$released->payment_number.' was reversed');
                ActivityLog::record('reversed', $released, ['reversal_reason' => [null, $shareReason]], 'Payment reversed: '.$shareReason);
                $share->id === $payment->id && $reversed = $released;
            }

            return $reversed ?? throw ValidationException::withMessages(['payment' => 'The payment no longer exists.']);
        });
    }

    /**
     * The live payments that share this payment's M-Pesa receipt (a split between customers), itself
     * first; just the payment itself when it is not part of a split.
     *
     * @return Collection<int, Payment>
     */
    public function splitShares(Payment $payment): Collection
    {
        // Only a receipt split on the M-Pesa page is one payment in several shares. Two entries typed by hand
        // with the same code (one of them a mistake) are separate: reversing the wrong one reversed both.
        $code = strtoupper(trim((string) $payment->transaction_reference));
        $fromStatement = $code !== '' && MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [$code])
            // (Also once a repeat notification sent it back to review: it was still recorded on the M-Pesa page.)
            ->where(fn ($q) => $q->where('status', MpesaTransaction::RECORDED)->orWhereNotNull('payment_id'))->exists();
        $shares = $payment->method === 'MPESA' && $fromStatement
            // M-Pesa shares only: a bank payment that happens to carry the same reference is someone else's money.
            ? Payment::query()->whereNull('reversed_at')->whereKeyNot($payment->id)->where('method', 'MPESA')
                ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim((string) $payment->transaction_reference))])
                ->orderBy('id')->get()
            : new Collection;

        return new Collection([$payment, ...$shares->all()]);
    }

    /** @return Payment the new payment on the receiving customer */
    public function transfer(Payment $payment, Customer $to, User $actor, string $reason): Payment
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($payment, $to, $actor, $reason) {
            $fromId = (int) Payment::query()->whereKey($payment->id)->value('customer_id');
            if ($fromId === $to->id) {
                throw ValidationException::withMessages(['transferTo' => 'Choose a different customer: the payment is already on this account.']);
            }
            // The receipt first, like every other payment path (a move and a hand-typed entry of the same code
            // deadlocked); then customers in id order, so two opposite transfers cannot deadlock.
            $this->payments->lockReference(Payment::query()->whereKey($payment->id)->value('transaction_reference'));
            $locked = Customer::query()->whereIn('id', [$fromId, $to->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked->get($fromId) ?? throw ValidationException::withMessages(['payment' => 'The payment no longer exists.']);
            $to = $locked->get($to->id) ?? throw ValidationException::withMessages(['transferTo' => 'That customer no longer exists.']);
            if ($to->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['transferTo' => 'Payments can only be moved to an active customer.']);
            }
            $actor = Staff::admin($actor);

            // A share of a split M-Pesa receipt shares its code with the other shares: moving it is allowed.
            $isSplitShare = $this->splitShares($payment)->count() > 1;
            $original = $this->release($payment, $from, $actor, 'Moved to '.$to->customer_number.': '.$reason);
            $this->payments->reallocateOldestFirst($from, $actor, 'payment '.$original->payment_number.' was moved to another customer');
            app(EarlyPaymentDiscounts::class)->withdrawFor($original, $actor, 'payment '.$original->payment_number.' was moved to another customer');
            app(ReconnectionService::class)->withdrawIneligibleApprovals($from, $actor, 'payment '.$original->payment_number.' was moved to another customer');

            $moved = $this->payments->recordAndAllocate(
                $to,
                null,
                (string) $original->amount,
                $original->method,
                $original->paid_at,
                $actor,
                $original->transaction_reference,
                // (Re-dated out of a closed month: its real M-Pesa time goes with it, as the new owner paid then.)
                notes: trim('Moved from '.$from->customer_number.' ('.$original->payment_number.'): '.$reason
                    .(preg_match('/(M-Pesa time [^:]+:\d{2}: .+ was closed, so it is recorded today\.)/u', (string) $original->notes, $time) === 1 ? ' · '.$time[1] : '')),
                operationKey: 'transfer:'.$original->id,
                // Already accepted once: a split share, a reference confirmed as shared, or a non-M-Pesa
                // reference (deposit slips repeat). Moving it used to be refused, and the dialog hid why.
                allowRepeatedReference: $isSplitShare || (bool) $original->reference_shared || $original->method !== 'MPESA'
                    // (or one confirmed under a receipt set aside as not a customer payment)
                    || MpesaTransaction::query()->whereRaw('UPPER(TRIM(trans_id)) = ?', [strtoupper(trim((string) $original->transaction_reference))])
                        ->where('payment_id', $original->id)->where('note', 'like', 'Set aside, then confirmed%')->exists()
                    // (or one recorded on purpose over a bank or cash entry of the same code)
                    || (Payment::query()->whereNull('reversed_at')->where('method', '!=', 'MPESA')
                        ->whereRaw('UPPER(TRIM(transaction_reference)) = ?', [strtoupper(trim((string) $original->transaction_reference))])->exists()),
            );
            // Its original date is older than the receiving customer's later payments: apply theirs in order too.
            $this->payments->reallocateOldestFirst($to, $actor, 'payment moved in from '.$from->customer_number);
            $moved->forceFill(['transferred_from_payment_id' => $original->id])->save();
            $original->forceFill(['transferred_to_payment_id' => $moved->id])->save();

            MpesaTransaction::query()->where('payment_id', $original->id)->get()->each(fn (MpesaTransaction $row) => $row->update([
                'payment_id' => $moved->id, 'customer_id' => $to->id,
                // (A receipt set aside then confirmed keeps saying so: undoing it later puts it back aside.)
                'note' => str_starts_with((string) $row->note, 'Set aside, then')
                    ? $row->note.' Moved from '.$from->customer_number.' to '.$to->customer_number.'.'
                    : 'Moved from '.$from->customer_number.' to '.$to->customer_number.': '.$reason,
                'resolved_by' => $actor->id, 'resolved_at' => now(),
            ]));

            ActivityLog::record('transferred', $original, ['customer' => [$from->customer_number, $to->customer_number]], 'Payment moved to '.$to->customer_number.' as '.$moved->payment_number.': '.$reason);

            return $moved;
        });
    }

    /** Mark the payment reversed and release its allocations. The customer must already be locked. */
    private function release(Payment $payment, Customer $customer, User $actor, string $reason): Payment
    {
        $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
        if ($payment->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['payment' => 'The payment changed while it was being reversed. Please try again.']);
        }
        if ($payment->reversed_at !== null) {
            // (Moved by another administrator meanwhile: say where, not "reversed", which read as money taken off.)
            $movedTo = Payment::query()->where('transferred_from_payment_id', $payment->id)->with('customer:id,customer_number,name')->first();
            throw ValidationException::withMessages(['payment' => $movedTo !== null
                ? 'This payment was already moved to '.$movedTo->customer?->customer_number.' ('.$movedTo->customer?->name.') on '.$payment->reversed_at->timezone(config('app.business_timezone'))->format('j M Y').'. Nothing more was changed.'
                : 'This payment was already reversed on '.$payment->reversed_at->timezone(config('app.business_timezone'))->format('j M Y').'.']);
        }

        $allocations = PaymentAllocation::query()->where('payment_id', $payment->id)->orderBy('id')->lockForUpdate()->get();
        $billIds = [];
        foreach ($allocations as $allocation) {
            if (Decimal::compare((string) $allocation->amount, '0') === 0) {
                continue;
            }
            PaymentAllocationAdjustment::create([
                'payment_allocation_id' => $allocation->id,
                'previous_amount' => (string) $allocation->amount,
                'new_amount' => '0.00',
                'reason' => 'Payment '.$payment->payment_number.' reversed: '.$reason,
                'adjusted_by' => $actor->id,
            ]);
            $allocation->update(['amount' => '0.00']);
            if ($allocation->bill_id !== null) {
                $billIds[] = $allocation->bill_id;
            }
        }

        // A void bill stays void; only live bills reopen.
        foreach (Bill::query()->whereIn('id', array_unique($billIds))->where('status', '<>', BillStatus::Void->value)->orderBy('id')->lockForUpdate()->get() as $bill) {
            $allocated = (string) $bill->paymentAllocations()->sum('amount');
            $bill->update(['status' => match (true) {
                Decimal::compare($allocated, (string) $bill->total_charges) >= 0 => 'PAID',
                Decimal::compare($allocated, '0') > 0 => BillStatus::PartiallyPaid->value,
                default => BillStatus::Unpaid->value,
            }]);
        }

        $payment->forceFill(['reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => $reason])->save();

        return $payment;
    }

    /** M-Pesa money that really arrived must not vanish: a reversed M-Pesa payment goes back for review. */
    private function returnToMpesaReview(Payment $payment, string $reason): void
    {
        // A receipt M-Pesa itself took back: reversing its payment was the fix, there is no money to assign
        // (sent back for review, a colleague credited KES 1,500 that was never received).
        MpesaTransaction::query()->where('payment_id', $payment->id)->whereNotNull('mpesa_reversed_at')->update([
            'status' => MpesaTransaction::IGNORED, 'payment_id' => null,
            'note' => 'M-Pesa reversed this receipt and its payment was reversed ('.$reason.'): no money was received.',
            'updated_at' => now(),
        ]);
        // One set aside as not a customer payment, then confirmed as one: undoing that puts it back aside.
        MpesaTransaction::query()->where('payment_id', $payment->id)->where('note', 'like', 'Set aside, then confirmed%')->update([
            'status' => MpesaTransaction::IGNORED, 'payment_id' => null,
            'note' => 'Set aside again: its payment was reversed ('.$reason.').', 'updated_at' => now(),
        ]);
        MpesaTransaction::query()->where('payment_id', $payment->id)->update([
            'status' => MpesaTransaction::NEEDS_REVIEW, 'payment_id' => null,
            'note' => 'The payment recorded from this receipt was reversed ('.$reason.'). Assign it to the right customer, or ignore it if it was a duplicate.',
            'resolved_by' => null, 'resolved_at' => null, 'updated_at' => now(),
        ]);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages(['reason' => 'Say why the payment is being reversed (at least '.self::MIN_REASON.' characters).']);
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Keep the reason under 500 characters.']);
        }

        return $reason;
    }
}

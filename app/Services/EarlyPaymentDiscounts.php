<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * The billing engine, part 3 (owner's choices, 3 Dec 2026): an early payment discount. A bill on a tariff with
 * one offers a percentage of its water charge (bills.early_discount_amount) if paid in full by a date
 * (bills.early_discount_by). When a payment completes it in time, the discount is credited to the account, once
 * per bill (an EARLY_DISCOUNT credit adjustment for the bill and that payment): like any credit, it lowers the
 * balance and the next bill shows it covered. When that payment is later reversed or moved to another customer
 * and the bill is no longer paid in full, the discount is taken back by a matching EARLY_DISCOUNT_BACK debit, so
 * the statement shows both.
 *
 * Called inside the payment transactions (PaymentService, PaymentReversalService), under the customer's lock.
 */
final class EarlyPaymentDiscounts
{
    /** After a bill became paid in full: credit its discount if the payment that completed it came in time. */
    public function grantIfEarned(int $billId): ?AccountAdjustment
    {
        $bill = Bill::query()->with('connection:id,customer_id')->find($billId);
        if ($bill === null || $bill->status !== 'PAID' || $bill->early_discount_amount === null || $bill->early_discount_by === null
            || Decimal::compare((string) $bill->early_discount_amount, '0') <= 0 || $this->live($bill->id) !== null) {
            return null;
        }
        // The payment that completed it: the latest money put on it.
        $allocation = PaymentAllocation::query()->where('bill_id', $bill->id)->where('amount', '>', 0)->orderByDesc('id')->first();
        $payment = $allocation !== null ? Payment::query()->find($allocation->payment_id) : null;
        if ($payment === null) {
            return null;
        }
        // Paid when the money came in, or when the bill was issued if the money was already on the account
        // (credit that covered it the day it was made counts as paying it then).
        $issued = CarbonImmutable::parse((string) $bill->getRawOriginal('created_at'), 'UTC')->setTimezone(BusinessDate::timezone())->toDateString();
        $paidOn = $payment->paid_at->copy()->setTimezone(BusinessDate::timezone())->toDateString();
        $completed = max($issued, $paidOn);
        if ($completed > $bill->early_discount_by->toDateString()) {
            return null;
        }

        return AccountAdjustment::query()->create([
            'customer_id' => $bill->connection->customer_id, 'connection_id' => $bill->connection_id,
            'type' => AdjustmentType::CreditAdjustment->value, 'category' => AccountAdjustment::EARLY_DISCOUNT,
            'amount' => (string) $bill->early_discount_amount, 'adjustment_date' => $completed,
            'reference' => 'DISCOUNT-'.$bill->bill_number,
            'reason' => 'Early payment discount: '.$bill->bill_number.' paid in full by '.$bill->early_discount_by->format('j M Y').'.',
            'created_by' => $payment->recorded_by, 'bill_id' => $bill->id, 'earned_by_payment_id' => $payment->id,
        ]);
    }

    /**
     * After a payment was reversed or moved to another customer (and the customer's other money spread again):
     * take back each discount it earned on a bill that is no longer paid in full.
     */
    public function withdrawFor(Payment $payment, User $actor, string $why): void
    {
        $discounts = AccountAdjustment::query()->where('category', AccountAdjustment::EARLY_DISCOUNT)->where('earned_by_payment_id', $payment->id)->get();
        foreach ($discounts as $discount) {
            $bill = Bill::query()->find($discount->bill_id);
            if ($bill === null || $bill->status === 'PAID' || $this->live((int) $discount->bill_id)?->id !== $discount->id) {
                continue;
            }
            AccountAdjustment::query()->create([
                'customer_id' => $discount->customer_id, 'connection_id' => $discount->connection_id,
                'type' => AdjustmentType::DebitAdjustment->value, 'category' => AccountAdjustment::EARLY_DISCOUNT_BACK,
                'amount' => (string) $discount->amount, 'adjustment_date' => BusinessDate::today()->toDateString(),
                'reference' => 'DISCOUNT-BACK-'.$bill->bill_number,
                'reason' => 'Early payment discount taken back: '.$bill->bill_number.' is no longer paid in full ('.$why.').',
                'created_by' => $actor->id, 'bill_id' => $bill->id, 'earned_by_payment_id' => $payment->id,
            ])->forceFill(['undoes_adjustment_id' => $discount->id])->save();
        }
    }

    /**
     * After a corrected reading changed a bill whose discount was already earned (owner's choice, 28 Dec 2026): the
     * customer paid the first bill on time, so the discount stays, worked out again on the corrected water charge.
     * The old one is taken back and the new one credited, so the statement shows both.
     */
    public function followCorrection(Bill $bill, User $actor): void
    {
        $old = $this->live($bill->id);
        $amount = (string) ($bill->early_discount_amount ?? '0');
        if ($old === null || Decimal::compare((string) $old->amount, $amount) === 0) {
            return;
        }
        $shared = ['customer_id' => $old->customer_id, 'connection_id' => $old->connection_id, 'adjustment_date' => BusinessDate::today()->toDateString(),
            'created_by' => $actor->id, 'bill_id' => $bill->id, 'earned_by_payment_id' => $old->earned_by_payment_id];
        AccountAdjustment::query()->create([...$shared,
            'type' => AdjustmentType::DebitAdjustment->value, 'category' => AccountAdjustment::EARLY_DISCOUNT_BACK, 'amount' => (string) $old->amount,
            'reference' => 'DISCOUNT-BACK-'.$bill->bill_number,
            'reason' => 'Early payment discount worked out again: '.$bill->bill_number.' was corrected.',
        ])->forceFill(['undoes_adjustment_id' => $old->id])->save();
        if (Decimal::compare($amount, '0') > 0) {
            AccountAdjustment::query()->create([...$shared,
                'type' => AdjustmentType::CreditAdjustment->value, 'category' => AccountAdjustment::EARLY_DISCOUNT, 'amount' => $amount,
                'reference' => 'DISCOUNT-'.$bill->bill_number,
                'reason' => 'Early payment discount on the corrected bill '.$bill->bill_number.': the first bill was paid on time.',
            ]);
        }
    }

    /** The bill's discount still in force: credited and not taken back. */
    private function live(int $billId): ?AccountAdjustment
    {
        return AccountAdjustment::query()->where('bill_id', $billId)->where('category', AccountAdjustment::EARLY_DISCOUNT)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as back')->whereColumn('back.undoes_adjustment_id', 'account_adjustments.id'))
            ->orderByDesc('id')->first();
    }
}

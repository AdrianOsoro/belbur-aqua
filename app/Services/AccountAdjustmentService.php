<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Idempotency;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AccountAdjustmentService
{
    public function __construct(private PaymentService $payments) {}

    public function record(
        Customer $customer,
        string $type,
        string $amount,
        CarbonInterface $adjustmentDate,
        User $createdBy,
        string $reason,
        ?Connection $connection = null,
        ?string $reference = null,
        ?string $operationKey = null,
        ?string $category = null,
        ?string $refundMethod = null,
        bool $askIfRepeated = false,
    ): AccountAdjustment {
        Idempotency::assertValidKey($operationKey);
        if ($category !== null && ! in_array([$category, $type], [['REFUND', AdjustmentType::DebitAdjustment->value], ['WRITE_OFF', AdjustmentType::CreditAdjustment->value]], true)) {
            throw ValidationException::withMessages(['type' => 'Invalid adjustment category.']);
        }
        if (! in_array($type, [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value, AdjustmentType::CreditAdjustment->value], true)) {
            throw ValidationException::withMessages(['type' => 'Invalid account adjustment type.']);
        }
        try {
            $amount = Decimal::nonNegative($amount, 2);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => 'Enter a valid adjustment amount below 10,000,000,000.']);
        }
        if (Decimal::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'Adjustment amount must be greater than zero.']);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'An adjustment reason is required.']);
        }
        if ($reference !== null && mb_strlen($reference) > 255) {
            throw ValidationException::withMessages(['reference' => 'Adjustment reference must not exceed 255 characters.']);
        }
        $date = $adjustmentDate->toDateString();
        // Dated as a payment would be: not in the future, and not inside a month already closed (the close dialog
        // says later corrections go in as adjustments: in an open month, not back into the closed one).
        if (BusinessDate::isFuture($adjustmentDate)) {
            throw ValidationException::withMessages(['adjustmentDate' => 'The adjustment date cannot be in the future.']);
        }
        if (BusinessDate::isLongAgo($adjustmentDate)) {
            throw ValidationException::withMessages(['adjustmentDate' => 'The adjustment date '.BusinessDate::LONG_AGO_MESSAGE]);
        }
        $hash = Idempotency::hash([
            'customer' => $customer->id, 'connection' => $connection?->id, 'actor' => $createdBy->id,
            'type' => $type, 'amount' => $amount, 'date' => $date,
            'reference' => $reference, 'reason' => $reason,
        ] + ($category !== null ? ['category' => $category] : []) + ($refundMethod !== null ? ['refund_method' => $refundMethod] : []));

        try {
            return DB::transaction(function () use ($customer, $type, $amount, $date, $adjustmentDate, $createdBy, $reason, $connection, $reference, $operationKey, $hash, $category, $refundMethod, $askIfRepeated) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $createdBy = Staff::admin($createdBy);
                if ($existing = Idempotency::replay(AccountAdjustment::query(), $operationKey, $hash)) {
                    return $existing;
                }
                // Inside the transaction: the month cannot be closed between this answer and the entry.
                if (app(BillingPeriodService::class)->isClosed($adjustmentDate)) {
                    throw ValidationException::withMessages(['adjustmentDate' => $adjustmentDate->format('F Y').' is closed: date the adjustment in an open month (today, usually).']);
                }
                // The same adjustment, refund or write-off for this customer a few minutes ago, asked under the lock (two
                // admins at once both recorded it). Asked by the forms; refunds and write-offs are refused outright
                // within two minutes (their forms have no box to confirm).
                $twin = AccountAdjustment::query()->with('createdBy:id,name')->where('customer_id', $customer->id)->where('type', $type)
                    ->where('amount', $amount)->where(fn ($q) => $category === null ? $q->whereNull('category') : $q->where('category', $category))
                    // (A refund by another method or with another reference is another refund.)
                    ->when($category === 'REFUND', fn ($q) => $q->where('refund_method', $refundMethod)->where('reference', $reference))
                    ->where('created_at', '>=', now()->subMinutes($category === null ? 10 : 2))->latest('id')->first();
                if ($twin !== null && ($askIfRepeated || $category !== null)) {
                    throw ValidationException::withMessages([$category === null ? 'confirmRepeat' : 'amount' => 'The same '.($category === 'REFUND' ? 'refund' : ($category === 'WRITE_OFF' ? 'write-off' : 'adjustment'))
                        .' (KES '.Decimal::format((string) $twin->amount).') was recorded for this customer at '.$twin->created_at?->timezone(BusinessDate::timezone())->format('H:i')
                        .($twin->createdBy ? ' by '.$twin->createdBy->name : '').'.'.($category === null ? ' If this is another one, tick the box and save again.' : ' Reload the account to see it.')]);
                }
                // No new debt on an inactive account: nobody chases it (refunds of credit are still allowed).
                // (A credit as well: it would sit where no list shows it, as a payment would.)
                if ($customer->status !== 'ACTIVE' && $category === null) {
                    throw ValidationException::withMessages(['type' => $customer->name.' is inactive: reactivate the customer before adjusting the account.']);
                }
                // One opening balance per customer, checked under the customer's lock: two admins saving at once
                // both passed the form's check and doubled the starting debt.
                // (Also one confirmed at go-live as a credit or as nothing owed: no second starting debt.)
                if ($type === AdjustmentType::OpeningBalance->value && (AccountAdjustment::query()->where('customer_id', $customer->id)->where('type', AdjustmentType::OpeningBalance->value)->exists()
                    || CutoverEvent::query()->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_BALANCE)->exists())) {
                    throw ValidationException::withMessages(['type' => 'This customer already has an opening balance. Use a debit or credit adjustment to change it.']);
                }
                if ($connection !== null) {
                    $connection = Connection::query()->lockForUpdate()->findOrFail($connection->id);
                    if ($connection->customer_id !== $customer->id) {
                        throw ValidationException::withMessages(['connection' => 'The connection does not belong to this customer.']);
                    }
                }

                $adjustment = AccountAdjustment::create([
                    'customer_id' => $customer->id, 'connection_id' => $connection?->id,
                    'type' => $type, 'amount' => $amount, 'adjustment_date' => $date,
                    'reference' => $reference, 'reason' => $reason, 'created_by' => $createdBy->id, 'category' => $category, 'refund_method' => $refundMethod,
                    'operation_key' => $operationKey,
                    'operation_payload_hash' => $operationKey === null ? null : $hash,
                ]);

                if ($type !== AdjustmentType::CreditAdjustment->value) {
                    $this->payments->applyCustomerCredit($customer);
                }

                return $adjustment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A global key can race across customers; the failed transaction has rolled back.
            return Idempotency::replay(AccountAdjustment::query(), $operationKey, $hash) ?? throw $e;
        }
    }
}

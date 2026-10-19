<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class AccountAdjustmentService
{
    private function existingOperation(?string $key, string $hash): ?AccountAdjustment
    {
        $existing = $key === null ? null : AccountAdjustment::query()->where('operation_key', $key)->first();
        if ($existing && $existing->operation_payload_hash !== $hash) {
            throw new RuntimeException('This operation key has already been used for a different account adjustment.');
        }

        return $existing;
    }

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
    ): AccountAdjustment {
        if ($operationKey !== null && preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/', $operationKey) !== 1) {
            throw new RuntimeException('Operation key must contain 1–100 letters, numbers, dots, underscores, colons or hyphens.');
        }
        if (! in_array($type, ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT', 'CREDIT_ADJUSTMENT'], true)) {
            throw new RuntimeException('Invalid account adjustment type.');
        }
        try {
            $amount = Decimal::normalize($amount, 2);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Adjustment amount must be a valid decimal.', previous: $e);
        }
        if (Decimal::compare($amount, '0', 2) <= 0) {
            throw new RuntimeException('Adjustment amount must be greater than zero.');
        }
        if (Decimal::compare($amount, '9999999999.99', 2) > 0) {
            throw new RuntimeException('Adjustment amount exceeds the supported range.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('An adjustment reason is required.');
        }
        if ($reference !== null && mb_strlen($reference) > 255) {
            throw new RuntimeException('Adjustment reference must not exceed 255 characters.');
        }
        $date = $adjustmentDate->toDateString();
        $hash = hash('sha256', json_encode([
            'customer' => $customer->id, 'connection' => $connection?->id, 'actor' => $createdBy->id,
            'type' => $type, 'amount' => $amount, 'date' => $date,
            'reference' => $reference, 'reason' => $reason,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($customer, $type, $amount, $date, $createdBy, $reason, $connection, $reference, $operationKey, $hash) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                CustomerMigrationHold::assertClear($customer);
                if ($existing = $this->existingOperation($operationKey, $hash)) {
                    return $existing;
                }
                if ($connection !== null) {
                    $connection = Connection::query()->lockForUpdate()->findOrFail($connection->id);
                    if ($connection->customer_id !== $customer->id) {
                        throw new RuntimeException('The connection does not belong to this customer.');
                    }
                }

                $adjustment = AccountAdjustment::create([
                    'customer_id' => $customer->id, 'connection_id' => $connection?->id,
                    'type' => $type, 'amount' => $amount, 'adjustment_date' => $date,
                    'reference' => $reference, 'reason' => $reason, 'created_by' => $createdBy->id,
                    'operation_key' => $operationKey,
                    'operation_payload_hash' => $operationKey === null ? null : $hash,
                ]);

                if ($type !== 'CREDIT_ADJUSTMENT') {
                    app(PaymentService::class)->applyCustomerCredit($customer);
                }

                return $adjustment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Rollback releases locks; recheck the source hold before acknowledging a command replay.
            return DB::transaction(function () use ($customer, $operationKey, $hash, $e) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                CustomerMigrationHold::assertClear($customer);

                return $this->existingOperation($operationKey, $hash) ?? throw $e;
            });
        }
    }
}

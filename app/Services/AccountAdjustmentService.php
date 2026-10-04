<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AccountAdjustmentService
{
    public function record(
        Customer $customer,
        string $type,
        string $amount,
        CarbonInterface $adjustmentDate,
        User $createdBy,
        string $reason,
        ?Connection $connection = null,
        ?string $reference = null,
    ): AccountAdjustment {
        return DB::transaction(
            function () use (
                $customer,
                $type,
                $amount,
                $adjustmentDate,
                $createdBy,
                $reason,
                $connection,
                $reference,
            ) {
                $allowedTypes = [
                    'OPENING_BALANCE',
                    'DEBIT_ADJUSTMENT',
                    'CREDIT_ADJUSTMENT',
                ];

                if (! in_array(
                    $type,
                    $allowedTypes,
                    true
                )) {
                    throw new RuntimeException(
                        'Invalid account adjustment type.'
                    );
                }

                if ((float) $amount <= 0) {
                    throw new RuntimeException(
                        'Adjustment amount must be greater than zero.'
                    );
                }

                if (blank(trim($reason))) {
                    throw new RuntimeException(
                        'An adjustment reason is required.'
                    );
                }

                if (
                    $connection !== null
                    && $connection->customer_id
                        !== $customer->id
                ) {
                    throw new RuntimeException(
                        'The connection does not belong to this customer.'
                    );
                }

                return AccountAdjustment::create([
                    'customer_id' =>
                        $customer->id,

                    'connection_id' =>
                        $connection?->id,

                    'type' =>
                        $type,

                    'amount' =>
                        $amount,

                    'adjustment_date' =>
                        $adjustmentDate,

                    'reference' =>
                        $reference,

                    'reason' =>
                        trim($reason),

                    'created_by' =>
                        $createdBy->id,
                ]);
            }
        );
    }
}
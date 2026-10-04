<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ServiceFee;
use App\Models\ServiceFeePayment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceFeeService
{
    public function create(
        Connection $connection,
        string $standardFee,
        string $pipingFee,
        CarbonInterface $assessedAt,
        User $createdBy,
        ?string $notes = null,
    ): ServiceFee {
        return DB::transaction(function () use (
            $connection,
            $standardFee,
            $pipingFee,
            $assessedAt,
            $createdBy,
            $notes
        ) {
            if ($connection->serviceFee()->exists()) {
                throw ValidationException::withMessages([
                    'connection' =>
                        'This connection already has a New Service Fee.',
                ]);
            }

            if (bccomp($standardFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'standard_fee' =>
                        'The standard fee cannot be negative.',
                ]);
            }

            if (bccomp($pipingFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'piping_fee' =>
                        'The piping fee cannot be negative.',
                ]);
            }

            $required = bcadd(
                $standardFee,
                $pipingFee,
                2
            );

            if (bccomp($required, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    'standard_fee' =>
                        'The total New Service Fee must be greater than zero.',
                ]);
            }

            return ServiceFee::create([
                'connection_id' => $connection->id,
                'standard_fee' => $standardFee,
                'piping_fee' => $pipingFee,
                'assessed_at' => $assessedAt,
                'notes' => $notes,
                'created_by' => $createdBy->id,
            ]);
        });
    }

    public function required(ServiceFee $serviceFee): string
    {
        return bcadd(
            $serviceFee->standard_fee,
            $serviceFee->piping_fee,
            2
        );
    }

    public function paid(ServiceFee $serviceFee): string
    {
        return number_format(
            (float) $serviceFee
                ->payments()
                ->sum('amount'),
            2,
            '.',
            ''
        );
    }

    public function balance(ServiceFee $serviceFee): string
    {
        return bcsub(
            $this->required($serviceFee),
            $this->paid($serviceFee),
            2
        );
    }

    public function status(ServiceFee $serviceFee): string
    {
        $paid = $this->paid($serviceFee);
        $required = $this->required($serviceFee);

        if (bccomp($paid, '0.00', 2) === 0) {
            return 'UNPAID';
        }

        if (bccomp($paid, $required, 2) >= 0) {
            return 'PAID';
        }

        return 'PARTIALLY_PAID';
    }

    public function recordPayment(
        ServiceFee $serviceFee,
        string $amount,
        CarbonInterface $paymentDate,
        string $method,
        User $recordedBy,
        ?string $transactionReference = null,
        ?string $notes = null,
    ): ServiceFeePayment {
        return DB::transaction(function () use (
            $serviceFee,
            $amount,
            $paymentDate,
            $method,
            $recordedBy,
            $transactionReference,
            $notes
        ) {
            if (bccomp($amount, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' =>
                        'The payment amount must be greater than zero.',
                ]);
            }

            $balance = $this->balance($serviceFee);

            if (bccomp($amount, $balance, 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' =>
                        'The payment cannot exceed the remaining New Service Fee balance.',
                ]);
            }

            return ServiceFeePayment::create([
                'service_fee_id' => $serviceFee->id,
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'method' => $method,
                'transaction_reference' => $transactionReference,
                'notes' => $notes,
                'recorded_by' => $recordedBy->id,
            ]);
        });
    }
}
<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\ServiceFee;
use App\Models\ServiceFeePayment;
use App\Models\User;
use App\Support\CustomerMigrationHold;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ServiceFeeService
{
    private function money(string $value, string $field): string
    {
        try {
            $normalized = Decimal::normalize($value);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter a valid decimal amount.']);
        }
        if (Decimal::compare($value, '0', strlen($value)) < 0 || Decimal::compare($normalized, '9999999999.99') > 0) {
            throw ValidationException::withMessages([$field => 'Enter a non-negative amount below 10,000,000,000.']);
        }

        return $normalized;
    }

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
            $storedConnection = Connection::query()->whereKey($connection->id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            CustomerMigrationHold::assertClear($customer);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            if ($connection->customer_id !== $customer->id) {
                throw ValidationException::withMessages(['connection' => 'Connection ownership changed while assessing the fee. Please retry.']);
            }
            $standardFee = $this->money($standardFee, 'standard_fee');
            $pipingFee = $this->money($pipingFee, 'piping_fee');

            if ($connection->serviceFee()->exists()) {
                throw ValidationException::withMessages([
                    'connection' => 'This connection already has a New Service Fee.',
                ]);
            }

            if (Decimal::compare($standardFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'standard_fee' => 'The standard fee cannot be negative.',
                ]);
            }

            if (Decimal::compare($pipingFee, '0.00', 2) < 0) {
                throw ValidationException::withMessages([
                    'piping_fee' => 'The piping fee cannot be negative.',
                ]);
            }

            $required = Decimal::add(
                $standardFee,
                $pipingFee,
                2
            );

            if (Decimal::compare($required, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    'standard_fee' => 'The total New Service Fee must be greater than zero.',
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
        return Decimal::add(
            $serviceFee->standard_fee,
            $serviceFee->piping_fee,
            2
        );
    }

    public function paid(ServiceFee $serviceFee): string
    {
        return Decimal::normalize((string) $serviceFee->payments()->sum('amount'));
    }

    public function balance(ServiceFee $serviceFee): string
    {
        return Decimal::subtract(
            $this->required($serviceFee),
            $this->paid($serviceFee),
            2
        );
    }

    public function status(ServiceFee $serviceFee): string
    {
        $paid = $this->paid($serviceFee);
        $required = $this->required($serviceFee);

        if (Decimal::compare($paid, '0.00', 2) === 0) {
            return 'UNPAID';
        }

        if (Decimal::compare($paid, $required, 2) >= 0) {
            return 'PAID';
        }

        return 'PARTIALLY_PAID';
    }

    private function existingPaymentOperation(?string $key, string $hash): ?ServiceFeePayment
    {
        $existing = $key === null ? null : ServiceFeePayment::query()->where('operation_key', $key)->first();
        if ($existing && $existing->operation_payload_hash !== $hash) {
            throw ValidationException::withMessages([
                'amount' => 'This operation key has already been used for a different service fee payment.',
            ]);
        }

        return $existing;
    }

    public function recordPayment(
        ServiceFee $serviceFee,
        string $amount,
        CarbonInterface $paymentDate,
        string $method,
        User $recordedBy,
        ?string $transactionReference = null,
        ?string $notes = null,
        ?string $operationKey = null,
    ): ServiceFeePayment {
        if ($operationKey !== null && preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/', $operationKey) !== 1) {
            throw ValidationException::withMessages([
                'operation_key' => 'Operation key must contain 1–100 letters, numbers, dots, underscores, colons or hyphens.',
            ]);
        }
        $amount = $this->money($amount, 'amount');
        if (Decimal::compare($amount, '0.00') <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'The payment amount must be greater than zero.',
            ]);
        }
        if (! in_array($method, ['MPESA', 'CASH', 'BANK', 'OTHER'], true)) {
            throw ValidationException::withMessages(['method' => 'Invalid payment method.']);
        }
        if ($transactionReference !== null && mb_strlen($transactionReference) > 255) {
            throw ValidationException::withMessages(['transaction_reference' => 'Transaction reference must not exceed 255 characters.']);
        }
        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'Payment notes must not exceed 2000 characters.']);
        }
        $date = $paymentDate->toDateString();
        $hash = hash('sha256', json_encode([
            'service_fee' => $serviceFee->id, 'actor' => $recordedBy->id,
            'amount' => $amount, 'method' => $method, 'date' => $date,
            'reference' => $transactionReference, 'notes' => $notes,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use (
                $serviceFee,
                $amount,
                $date,
                $method,
                $recordedBy,
                $transactionReference,
                $notes,
                $operationKey,
                $hash
            ) {
                $storedFee = ServiceFee::query()->whereKey($serviceFee->id)->firstOrFail();
                $storedConnection = Connection::query()->whereKey($storedFee->connection_id)->firstOrFail();
                $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
                $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
                $serviceFee = ServiceFee::query()->whereKey($storedFee->id)->lockForUpdate()->firstOrFail();
                if ($connection->customer_id !== $customer->id || $serviceFee->connection_id !== $connection->id) {
                    throw ValidationException::withMessages(['amount' => 'Service fee ownership changed while recording the payment. Please retry.']);
                }
                // An exact receipt replay is read-only, including after settlement or a migration hold.
                if ($existing = $this->existingPaymentOperation($operationKey, $hash)) {
                    return $existing;
                }
                CustomerMigrationHold::assertClear($customer);

                $balance = $this->balance($serviceFee);

                if (Decimal::compare($amount, $balance, 2) > 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'The payment cannot exceed the remaining New Service Fee balance.',
                    ]);
                }

                return ServiceFeePayment::create([
                    'service_fee_id' => $serviceFee->id,
                    'amount' => $amount,
                    'payment_date' => $date,
                    'method' => $method,
                    'transaction_reference' => $transactionReference,
                    'notes' => $notes,
                    'recorded_by' => $recordedBy->id,
                    'operation_key' => $operationKey,
                    'operation_payload_hash' => $operationKey === null ? null : $hash,
                ]);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Different fee owners can race on a global key; query only after the failed transaction rolls back.
            return $this->existingPaymentOperation($operationKey, $hash) ?? throw $e;
        }
    }
}

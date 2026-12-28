<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ServiceFeeService
{
    public function __construct(private PaymentService $payments) {}

    private function money(string $value, string $field): string
    {
        try {
            return Decimal::nonNegative($value, 2);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'Enter a valid non-negative amount below 10,000,000,000.']);
        }
    }

    public function create(
        Connection $connection,
        string $standardFee,
        string $pipingFee,
        CarbonInterface $assessedAt,
        User $createdBy,
        ?string $notes = null,
    ): ServiceFee {
        // Dated as a payment would be: the assessment date is the fee's day in the journal, aged debt and statement
        // (one dated next year or in 1926 fell out of every month, one in a closed month changed its journal).
        if (BusinessDate::isFuture($assessedAt)) {
            throw ValidationException::withMessages(['assessedAt' => 'The assessment date cannot be in the future.']);
        }
        if (BusinessDate::isLongAgo($assessedAt)) {
            throw ValidationException::withMessages(['assessedAt' => 'The assessment date '.BusinessDate::LONG_AGO_MESSAGE]);
        }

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
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $createdBy = Staff::admin($createdBy);
            if ($connection->customer_id !== $customer->id) {
                throw ValidationException::withMessages(['connection' => 'Connection ownership changed while assessing the fee. Please retry.']);
            }
            // Inside the transaction: the month cannot be closed between this answer and the fee.
            if (app(BillingPeriodService::class)->isClosed($assessedAt)) {
                throw ValidationException::withMessages(['assessedAt' => $assessedAt->format('F Y').' is closed: date the fee in an open month (today, usually).']);
            }
            // Not on an inactive (closed) account: the debt could not be paid there, and no list shows it.
            if ($customer->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['connection' => $customer->name.' is inactive: reactivate the customer before charging a fee.']);
            }
            // Not on a closed connection (an application closed by another administrator while this form was open
            // was charged, and the customer owed a fee for a connection that will never be installed).
            if ($connection->status === 'CLOSED') {
                throw ValidationException::withMessages(['connection' => $connection->connection_number.' is closed: nothing was charged.']);
            }
            $standardFee = $this->money($standardFee, 'standard_fee');
            $pipingFee = $this->money($pipingFee, 'piping_fee');

            if (($existing = $connection->serviceFee()->with('createdBy:id,name')->first()) !== null) {
                throw ValidationException::withMessages([
                    'connection' => 'This connection already has a New Service Fee (KES '.Decimal::format(Decimal::add((string) $existing->standard_fee, (string) $existing->piping_fee))
                        .($existing->createdBy ? ', charged by '.$existing->createdBy->name : '').'). Nothing more was charged.',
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
        return Decimal::normalize((string) $serviceFee->allocations()->sum('amount'));
    }

    public function balance(ServiceFee $serviceFee): string
    {
        if ($serviceFee->isWaived()) {
            return '0.00';
        }

        return Decimal::subtract(
            $this->required($serviceFee),
            $this->paid($serviceFee),
            2
        );
    }

    public function status(ServiceFee $serviceFee): string
    {
        if ($serviceFee->isWaived()) {
            return 'WAIVED';
        }
        $paid = $this->paid($serviceFee);
        $required = $this->required($serviceFee);

        if (Decimal::compare($paid, '0.00', 2) === 0) {
            return BillStatus::Unpaid->value;
        }

        if (Decimal::compare($paid, $required, 2) >= 0) {
            return 'PAID';
        }

        return BillStatus::PartiallyPaid->value;
    }

    /**
     * Record a receipt for a new-service fee. It is an ordinary payment allocated to the fee,
     * recorded through PaymentService, and may not exceed the fee's remaining balance.
     */
    public function recordPayment(
        ServiceFee $serviceFee,
        string $amount,
        CarbonInterface $paymentDate,
        string $method,
        User $recordedBy,
        ?string $transactionReference = null,
        ?string $notes = null,
        ?string $operationKey = null,
        bool $allowRepeatedReference = false,
    ): Payment {
        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'Payment notes must not exceed 2000 characters.']);
        }
        if (app(BillingPeriodService::class)->isClosed($paymentDate)) {
            throw ValidationException::withMessages(['paymentDate' => $paymentDate->format('F Y').' is closed: date the payment in an open month, or reopen the month.']);
        }
        if ($serviceFee->isWaived()) {
            throw ValidationException::withMessages(['amount' => 'This new-service fee was waived: nothing more is owed on it. Record the payment against the account instead.']);
        }
        // Ownership is read from storage; PaymentService re-verifies it under its locks.
        $customer = ServiceFee::query()->with('connection.customer')->findOrFail($serviceFee->id)->connection->customer;

        return $this->payments->recordAndAllocate(
            $customer,
            null,
            $amount,
            $method,
            CarbonImmutable::parse($paymentDate->toDateString(), 'UTC'),
            $recordedBy,
            $transactionReference,
            $notes,
            $operationKey,
            serviceFee: $serviceFee,
            allowRepeatedReference: $allowRepeatedReference,
        );
    }
}

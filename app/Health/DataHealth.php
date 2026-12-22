<?php

namespace App\Health;

use App\Health\Checks\Integrity;
use App\Health\Checks\Issues;
use InvalidArgumentException;

/** Every data health check, in display order: urgent issues, other issues, then integrity. */
final class DataHealth
{
    /** @var list<class-string<Check>> */
    public const CHECKS = [
        Issues\DuplicatePaymentReference::class,
        Issues\IgnoredReceiptRecorded::class,
        Issues\UnbilledConnection::class,
        Issues\MissingTariff::class,
        Issues\UnusualConsumption::class,
        Issues\ZeroConsumption::class,
        Issues\MeterPatterns::class,
        Issues\StaffPatterns::class,
        Issues\EstimatedReading::class,
        Issues\MeterAccessProblem::class,
        Issues\MonthNotClosed::class,
        Issues\GoLiveIncomplete::class,
        Issues\ConnectionWithoutMeter::class,
        Issues\SharedPhoneNumber::class,
        Issues\LikelyDuplicateCustomers::class,
        Issues\MissingPhoneNumber::class,
        Integrity\BillingReadingWithoutBill::class,
        Integrity\MonitoringReadingWithBill::class,
        Integrity\BillReadingMismatch::class,
        Integrity\BillCheckerFindings::class,
        Integrity\EstimateCheckerFindings::class,
        Integrity\AllocationCheckerFindings::class,
        Integrity\BillingBaselineMismatch::class,
        Integrity\BillOverallocated::class,
        Integrity\PaymentOverallocated::class,
        Integrity\ReconnectionFeeOverallocated::class,
        Integrity\AdjustmentOverallocated::class,
        Integrity\ServiceFeeOverallocated::class,
        Integrity\AllocationCustomerMismatch::class,
        Integrity\BillStatusMismatch::class,
        Integrity\CreditNotApplied::class,
        Integrity\LedgerChangedOutsideApp::class,
    ];

    /** @var array<string, Check>|null */
    private ?array $checks = null;

    /** @return array<string, Check> keyed by check key */
    public function all(): array
    {
        if ($this->checks === null) {
            $this->checks = [];
            foreach (self::CHECKS as $class) {
                $check = app($class);
                $this->checks[$check->key()] = $check;
            }
        }

        return $this->checks;
    }

    public function get(string $key): Check
    {
        return $this->all()[$key] ?? throw new InvalidArgumentException('Unknown data health check: '.$key);
    }

    /** @return array<string, Check> */
    public function audience(string $audience): array
    {
        return array_filter($this->all(), fn (Check $check): bool => $check->audience() === $audience);
    }
}

<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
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
        $credit = Decimal::multiply($this->accounts->accountBalance($customer), '-1', 2);
        if (Decimal::compare($amount, $credit) > 0) {
            throw ValidationException::withMessages(['amount' => 'The customer only has KES '.Decimal::format(Decimal::compare($credit, '0') > 0 ? $credit : '0.00').' in credit.']);
        }
        if (trim($reference) === '') {
            throw ValidationException::withMessages(['reference' => 'Enter the M-Pesa or bank reference of the refund.']);
        }

        return $this->adjustments->record($customer, 'DEBIT_ADJUSTMENT', $amount, BusinessDate::today(), $actor,
            'Credit refunded by '.$method.': '.trim($reason), reference: trim($reference), operationKey: $operationKey, category: 'REFUND');
    }

    public function writeOff(Customer $customer, string $amount, string $reason, User $actor, ?string $operationKey = null): AccountAdjustment
    {
        $amount = $this->amount($amount);
        $owed = $this->accounts->accountBalance($customer);
        if (Decimal::compare($amount, $owed) > 0) {
            throw ValidationException::withMessages(['amount' => 'The customer owes KES '.Decimal::format(Decimal::compare($owed, '0') > 0 ? $owed : '0.00').'; you cannot write off more.']);
        }
        if (mb_strlen(trim($reason)) < 10) {
            throw ValidationException::withMessages(['reason' => 'Explain why this debt will not be collected (at least 10 characters).']);
        }

        return $this->adjustments->record($customer, 'CREDIT_ADJUSTMENT', $amount, BusinessDate::today(), $actor,
            'Written off: '.trim($reason), operationKey: $operationKey, category: 'WRITE_OFF');
    }

    private function amount(string $amount): string
    {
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

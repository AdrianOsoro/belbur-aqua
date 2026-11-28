<?php

namespace App\Support;

use App\Models\Customer;
use App\Mpesa\AccountMatcher;

/**
 * How a customer pays, for bills and text messages. Belbur collects through KCB's Paybill into one
 * account (BILLING_MPESA_ACCOUNT), followed by "#" and the customer's number so the payment can be matched
 * (8104670#10427); without an account, the customer's own number is the account (a Paybill of Belbur's own).
 */
final class PaymentInstructions
{
    public static function paybill(): string
    {
        return trim((string) config('billing.business.mpesa_paybill', ''));
    }

    public static function account(Customer $customer): string
    {
        $fixed = trim((string) config('billing.business.mpesa_account', ''));
        if ($fixed === '') {
            return (string) $customer->customer_number;
        }
        // Letters and digits only after the "#" (KCB's own example has no spaces or hyphens); the M-Pesa
        // matcher ignores punctuation, so a typed "104-27" still finds 10427.
        $reference = AccountMatcher::key((string) $customer->customer_number);

        return (bool) config('billing.business.mpesa_account_reference', true) && $reference !== '' ? $fixed.'#'.$reference : $fixed;
    }

    /** "Paybill 522533, Account 8104670#CUS0042", or empty when no Paybill is set. */
    public static function text(Customer $customer): string
    {
        return self::paybill() === '' ? '' : 'Paybill '.self::paybill().', Account '.self::account($customer);
    }
}

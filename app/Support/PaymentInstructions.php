<?php

namespace App\Support;

use App\Models\Customer;

/**
 * How a customer pays, for bills and text messages. Belbur collects through KCB's Paybill into one
 * bank account, so every customer uses the same account number (BILLING_MPESA_ACCOUNT); without it,
 * the customer's own number is the account (a Paybill of Belbur's own).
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

        return $fixed !== '' ? $fixed : (string) $customer->customer_number;
    }

    /** "Paybill 522533, Account 8104670", or empty when no Paybill is set. */
    public static function text(Customer $customer): string
    {
        return self::paybill() === '' ? '' : 'Paybill '.self::paybill().', Account '.self::account($customer);
    }
}

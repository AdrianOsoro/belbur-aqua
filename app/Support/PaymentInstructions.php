<?php

namespace App\Support;

use App\Models\Customer;
use App\Mpesa\AccountMatcher;
use App\Mpesa\Paybills;

/**
 * How a customer pays, for bills and text messages. Belbur collects through KCB's Paybill into one
 * account (BILLING_MPESA_ACCOUNT), followed by "#" and the customer's number so the payment can be matched
 * (8104670#10427); without an account, the customer's own number is the account (a Paybill of Belbur's own).
 * A second Paybill, Belbur's own, can be offered beside it (App\Mpesa\Paybills).
 */
final class PaymentInstructions
{
    /**
     * Every way this customer can pay, the one to name first at the front. Two when Belbur's own Paybill is offered
     * beside the collection account's.
     *
     * @return list<array{paybill: string, account: string, recommended: bool}>
     */
    public static function ways(Customer $customer): array
    {
        $ways = [];
        if (Paybills::main() !== '') {
            $ways[] = ['paybill' => Paybills::main(), 'account' => self::collectionAccount($customer), 'recommended' => false];
        }
        if (Paybills::own() !== '') {
            $first = $ways !== [] && (bool) config('billing.business.mpesa_own_first', false);
            $own = ['paybill' => Paybills::own(), 'account' => (string) $customer->customer_number, 'recommended' => $first];
            $ways = $first ? [$own, ...$ways] : [...$ways, $own];
        }

        return $ways;
    }

    /** The Paybill to name where there is room for one (texts). */
    public static function paybill(): string
    {
        return Paybills::own() !== '' && (Paybills::main() === '' || (bool) config('billing.business.mpesa_own_first', false)) ? Paybills::own() : Paybills::main();
    }

    /** The account number that goes with paybill(). */
    public static function account(Customer $customer): string
    {
        return self::ways($customer)[0]['account'] ?? self::collectionAccount($customer);
    }

    private static function collectionAccount(Customer $customer): string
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

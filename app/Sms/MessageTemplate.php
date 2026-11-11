<?php

namespace App\Sms;

use App\Models\Customer;
use App\Support\Decimal;
use App\Support\PaymentInstructions;

/**
 * Fills a message written by staff for one customer. Placeholders: {name}, {first_name},
 * {customer_number}, {balance}, {paybill}, {account} and {pay} ("Paybill 522533, Account 8104670").
 * Unknown placeholders are left as typed.
 */
final class MessageTemplate
{
    public const PLACEHOLDERS = ['{name}', '{first_name}', '{customer_number}', '{balance}', '{paybill}', '{account}', '{pay}'];

    public static function render(string $body, Customer $customer, ?string $balance = null): string
    {
        $balance ??= '0.00';
        $owed = Decimal::compare($balance, '0') > 0 ? 'KES '.Decimal::format($balance) : 'KES 0.00';

        return strtr($body, [
            '{name}' => $customer->name,
            '{first_name}' => strtok($customer->name, ' ') ?: $customer->name,
            '{customer_number}' => (string) $customer->customer_number,
            '{balance}' => $owed,
            '{paybill}' => PaymentInstructions::paybill(),
            '{account}' => PaymentInstructions::account($customer),
            '{pay}' => PaymentInstructions::text($customer),
        ]);
    }

    /** SMS parts a message uses: 160/153 characters for plain text, 70/67 with other characters. */
    public static function parts(string $text): int
    {
        $length = mb_strlen($text);
        if ($length === 0) {
            return 0;
        }
        $plain = preg_match('/\A[\x0A\x0D\x20-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà]*\z/u', $text) === 1;
        [$single, $multi] = $plain ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }
}

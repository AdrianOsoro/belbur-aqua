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

        // {balance} already says "KES": written as "KES {balance}" it read "KES KES 2,728.97".
        $body = (string) preg_replace('/\bKES\.?\s*\{balance\}/i', '{balance}', $body);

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

    /**
     * The longest this message can become once filled in: the longest customer name and number on file, a
     * large balance and the real payment details. Checked and costed on this, because the limit was checked
     * on the typed text and every text was then cut off after the placeholders were filled in.
     */
    public static function longest(string $body): string
    {
        $longestName = (string) (Customer::query()->orderByRaw('LENGTH(name) DESC')->value('name') ?? 'Customer');
        $longestNumber = (string) (Customer::query()->orderByRaw('LENGTH(customer_number) DESC')->value('customer_number') ?? '10000');
        $sample = new Customer(['name' => $longestName]);
        $sample->customer_number = $longestNumber;

        return Messenger::plain(self::render($body, $sample, '999999.99'), cut: false);
    }

    /** SMS parts a message uses: 160/153 characters for plain text, 70/67 with other characters. */
    /** Whether the text is all in the SMS (GSM-7) alphabet: one character outside it makes each part 70 long. */
    public static function gsm(string $text): bool
    {
        return preg_match('/\A[\x0A\x0D\x20-\x5F\x61-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€]*\z/u', $text) === 1;
    }

    /**
     * The characters that make a text cost more, as it will be sent: outside the SMS alphabet (every part then holds
     * 70 characters, not 160) or taking two places in it (^ { } [ ] ~ \ | €). Each listed once, in order.
     *
     * @return array{wide: list<string>, double: list<string>}
     */
    public static function costlyCharacters(string $text): array
    {
        $wide = $double = [];
        foreach (mb_str_split($text) as $character) {
            if (! self::gsm($character)) {
                $wide[$character] = true;
            } elseif (preg_match('/\A[\^{}\\\[\]~|€]\z/u', $character) === 1) {
                $double[$character] = true;
            }
        }

        return ['wide' => array_map('strval', array_keys($wide)), 'double' => array_map('strval', array_keys($double))];
    }

    public static function parts(string $text): int
    {
        $length = mb_strlen($text);
        if ($length === 0) {
            return 0;
        }
        // The SMS (GSM-7) alphabet: ASCII except the backtick, plus some accented letters. ^ { } [ ] ~ \ | and €
        // are in it but take two places each (the bill text's four "|" were counted as one place each, so a
        // text shown as 1 part was really 2). Anything else switches the whole text to UCS-2, 70 a part.
        $plain = self::gsm($text);
        if ($plain) {
            $length += preg_match_all('/[\^{}\\\[\]~|€]/u', $text);
        }
        [$single, $multi] = $plain ? [160, 153] : [70, 67];
        if (! $plain) {
            // UCS-2 counts 16-bit units: an emoji takes two (counted as one, a "3-part" text went as 4).
            $length = intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);
        }

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }
}

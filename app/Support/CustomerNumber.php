<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Customer numbers are what customers type after "#" on M-Pesa: a running number and one check digit
 * (10427 is 1042 and check digit 7), digits only so the phone shows its number pad and O/0 or I/1 cannot
 * be confused. The check digit (Damm's algorithm) means one mistyped digit, or two neighbouring digits
 * swapped, never gives another customer's number: the payment is left unmatched for the office instead
 * of being credited to the wrong account.
 *
 * The running number comes from the customer_number_base_seq sequence (from 1000, so numbers have five
 * digits until the 9,000th customer).
 */
final class CustomerNumber
{
    /** Damm's quasigroup table of order 10. */
    private const TABLE = [
        [0, 3, 1, 7, 5, 9, 8, 6, 4, 2],
        [7, 0, 9, 2, 1, 5, 4, 8, 6, 3],
        [4, 2, 0, 6, 8, 7, 1, 3, 5, 9],
        [1, 7, 5, 0, 9, 8, 3, 4, 2, 6],
        [6, 1, 2, 3, 0, 4, 5, 9, 7, 8],
        [3, 6, 7, 4, 2, 0, 9, 5, 8, 1],
        [5, 8, 6, 9, 7, 2, 0, 1, 3, 4],
        [8, 9, 4, 5, 3, 6, 2, 0, 1, 7],
        [9, 4, 3, 8, 6, 1, 7, 2, 0, 5],
        [2, 5, 8, 1, 4, 3, 6, 7, 9, 0],
    ];

    public const SEQUENCE = 'customer_number_base_seq';

    /** The next unused customer number. */
    public static function next(): string
    {
        return self::withCheckDigit((string) DB::scalar("SELECT nextval('".self::SEQUENCE."')"));
    }

    /** "1042" → "10427". */
    public static function withCheckDigit(string $base): string
    {
        return $base.self::checkDigit($base);
    }

    /** Whether a number is digits only and its last digit checks the others. */
    public static function isValid(?string $number): bool
    {
        return $number !== null && preg_match('/^\d{2,}$/', $number) === 1 && self::interim($number) === 0;
    }

    private static function checkDigit(string $base): int
    {
        if (preg_match('/^\d+$/', $base) !== 1) {
            throw new \InvalidArgumentException('A customer number is built from digits only.');
        }

        return self::interim($base);
    }

    private static function interim(string $digits): int
    {
        $interim = 0;
        foreach (str_split($digits) as $digit) {
            $interim = self::TABLE[$interim][(int) $digit];
        }

        return $interim;
    }
}

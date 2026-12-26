<?php

namespace App\Support;

use InvalidArgumentException;

final class Decimal
{
    /** @return numeric-string */
    public static function normalize(string $value, int $scale = 2): string
    {
        self::validate($value, $scale);
        $negative = str_starts_with($value, '-');
        /** @var numeric-string $absolute */
        $absolute = ltrim($value, '+-');
        $fraction = self::fractionDigits($value);
        $result = bcadd($absolute, '0', $scale);

        // BCMath truncates; inspect the first discarded digit to round ties away from zero.
        if ($fraction > $scale && (int) explode('.', $absolute)[1][$scale] >= 5) {
            /** @var numeric-string&non-falsy-string $unit */
            $unit = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
            $result = bcadd($result, $unit, $scale);
        }

        return $negative ? bcsub('0', $result, $scale) : $result;
    }

    /** @return numeric-string */
    public static function add(string $left, string $right, int $scale = 2): string
    {
        self::validate($left, $scale);
        self::validate($right, $scale);

        return self::normalize(bcadd($left, $right, max($scale, self::fractionDigits($left), self::fractionDigits($right))), $scale);
    }

    /** @return numeric-string */
    public static function subtract(string $left, string $right, int $scale = 2): string
    {
        self::validate($left, $scale);
        self::validate($right, $scale);

        return self::normalize(bcsub($left, $right, max($scale, self::fractionDigits($left), self::fractionDigits($right))), $scale);
    }

    /** @return numeric-string */
    public static function multiply(string $left, string $right, int $scale = 2): string
    {
        self::validate($left, $scale);
        self::validate($right, $scale);

        return self::normalize(bcmul($left, $right, max($scale, self::fractionDigits($left) + self::fractionDigits($right))), $scale);
    }

    /**
     * Normalize a value for a non-negative NUMERIC(12, 2) money or NUMERIC(12, 4) reading column.
     * Any negative input is rejected, even one that would round to zero.
     *
     * @return numeric-string
     */
    public static function nonNegative(string $value, int $scale): string
    {
        self::validate($value, $scale);
        $normalized = self::normalize($value, $scale);
        $maximum = $scale === 4 ? '99999999.9999' : '9999999999.99';
        if (bccomp($value, '0', self::fractionDigits($value)) < 0 || bccomp($normalized, $maximum, $scale) > 0) {
            throw new InvalidArgumentException('Expected a non-negative decimal within the supported range.');
        }

        return $normalized;
    }

    /** Thousands-separated display string ("1,234.50", "-808.45") without a float round trip. */
    /**
     * A money amount typed by a person or read from a statement, as a 2-decimal string, or null when it
     * is not a clear positive-or-zero amount. Accepts what people really type: spaces, a currency word
     * ("KES 1,000", "Ksh. 500", "Sh 20"), thousands commas ("1,000,000.50"). Refuses anything ambiguous
     * rather than guessing: "1,5", "1e3", "-50", "12.345" (more than 2 decimals), letters.
     *
     * $signed: a balance, where a leading "-" means credit (and "+" is allowed): the one parser for opening
     * balances too, which had two of their own on the go-live screen.
     */
    public static function fromMoneyInput(string $input, bool $signed = false): ?string
    {
        $text = (string) preg_replace('/[\s\x{00A0}]+/u', '', $input);
        $sign = '';
        if ($signed && preg_match('/\A([+-])(.*)\z/', $text, $m) === 1) {
            [$sign, $text] = [$m[1] === '-' ? '-' : '', $m[2]];
        }
        $text = (string) preg_replace('/\A(?:KES|KSHS?|SH)\.?/i', '', $text);
        if (preg_match('/\A\d{1,3}(?:,\d{3})+(?:\.\d+)?\z/', $text) === 1) {
            $text = str_replace(',', '', $text);
        }
        if (preg_match('/\A\d+(?:\.\d{1,2})?\z/', $text) !== 1) {
            return null;
        }
        $amount = self::normalize($text, 2);

        return $sign === '-' && self::compare($amount, '0') !== 0 ? '-'.$amount : $amount;
    }

    /**
     * A quantity such as a meter reading, grouped and without trailing zeros: 22107.0000 → "22,107",
     * 0.1000 → "0.1", 44.4665 → "44.4665". Money keeps format() with its two decimals.
     */
    public static function quantity(string $value, int $maxScale = 4): string
    {
        $formatted = self::format($value, $maxScale);

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }

    public static function format(string $value, int $scale = 2): string
    {
        $normalized = self::normalize($value === '' ? '0' : $value, $scale);
        $negative = str_starts_with($normalized, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($normalized, '-')), 2, '');
        $grouped = ltrim(strrev(implode(',', str_split(strrev($integer), 3))), ',');

        return ($negative ? '-' : '').$grouped.($scale > 0 ? '.'.$fraction : '');
    }

    /**
     * An amount a customer is asked to pay, as whole shillings rounded up: "1523.34" → "1,524". M-Pesa takes no cents
     * and customers asked how to pay the ".34" (client, 26 Dec 2026). Only what we ask for: the bill and the account keep
     * their cents, and what is paid over becomes credit like any overpayment. Nothing owed (or credit) is "0".
     */
    public static function toPay(string $amount): string
    {
        return self::format(self::wholeUp($amount), 0);
    }

    /** @return numeric-string whole shillings, rounded up; "0" when nothing is owed */
    public static function wholeUp(string $amount): string
    {
        $amount = self::normalize($amount);
        if (self::compare($amount, '0') <= 0) {
            return '0';
        }

        return bccomp($amount, bcadd($amount, '0', 0), 2) > 0 ? bcadd($amount, '1', 0) : bcadd($amount, '0', 0);
    }

    public static function compare(string $left, string $right, int $scale = 2): int
    {
        return bccomp(self::normalize($left, $scale), self::normalize($right, $scale), $scale);
    }

    /** @phpstan-assert numeric-string $value */
    private static function validate(string $value, int $scale): void
    {
        if ($scale < 0 || preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $value) !== 1) {
            throw new InvalidArgumentException('Expected a plain decimal string and a non-negative scale.');
        }
    }

    private static function fractionDigits(string $value): int
    {
        $point = strpos($value, '.');

        return $point === false ? 0 : strlen($value) - $point - 1;
    }
}

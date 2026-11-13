<?php

namespace App\Support;

/**
 * CSV rows that are safe to open in Excel or LibreOffice. A cell starting with = + - @ (or a tab or
 * carriage return) is run as a formula: a customer name such as =HYPERLINK("http://…") would execute when
 * the export is opened. Such text gets a leading apostrophe; plain numbers (including negative balances
 * like -500.00) are left as they are so totals still add up.
 */
final class Csv
{
    /**
     * @param  resource  $handle
     * @param  array<array-key, mixed>  $fields
     */
    public static function row($handle, array $fields, string $separator = ',', string $enclosure = '"', string $escape = ''): void
    {
        fputcsv($handle, array_map(self::cell(...), $fields), $separator, $enclosure, $escape);
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}

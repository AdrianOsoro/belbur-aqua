<?php

namespace App\Imports\Customers;

use App\Sms\PhoneNumber;
use App\Support\BusinessDate;

/**
 * Validates and normalizes one source row; CustomerImporter decides what to create from it.
 *
 * @phpstan-type ImportIssue array{code: string, field: string, message: string, severity: string}
 * @phpstan-type ParsedDecimal array{negative: bool, integer: string, fraction: string}
 */
final class CustomerImportNormalizer implements NormalizesImportRows
{
    private const HEADERS = [
        'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
        'OpeningReading', 'OpeningReadingDate', 'OpeningArrears', 'Status', 'DisconnectedDate',
        'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
    ];

    private const DATE_FIELDS = ['ConnectionDate', 'OpeningReadingDate', 'DisconnectedDate', 'ReconnectedDate'];

    private const TYPES = ['text', 'number', 'date', 'formula', 'error'];

    private const MAX_LENGTH = 4096;

    private const MAX_EXPONENT = 4096;

    /**
     * Numeric cells must supply their raw numeric token, not a binary floating-point value.
     * Missing type metadata defaults to text; missing/empty optional cells become null.
     * Text identifiers are never trimmed, including when whitespace makes them invalid.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $types
     * @return array{normalized: array<string, ?string>, issues: list<ImportIssue>}
     */
    public function normalize(array $values, array $types): array
    {
        $normalized = [];
        $issues = [];
        $today = BusinessDate::today()->format('Y-m-d');

        foreach (self::HEADERS as $field) {
            $value = $values[$field] ?? null;
            $type = $types[$field] ?? 'text';

            $normalized[$field] = $this->normalizeCell($field, $value, $type, $today, $issues);
        }

        foreach (['CustomerID', 'Name'] as $field) {
            if ($normalized[$field] === null) {
                $issues[] = $this->issue('REQUIRED', $field, 'This source field is required.');
            }
        }

        $this->validateChronology($normalized, $issues);

        return ['normalized' => $normalized, 'issues' => $issues];
    }

    public function normalizeAll(array $rows): array
    {
        return array_map(fn (array $row): array => $this->normalize($row['values'], $row['types']), $rows);
    }

    /** @param list<ImportIssue> $issues */
    private function normalizeCell(string $field, mixed $value, mixed $type, string $today, array &$issues): ?string
    {
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            $issues[] = $this->issue('INVALID_CELL_TYPE', $field, 'The source cell type is not supported.');

            return null;
        }

        if ($type === 'formula' || $type === 'error') {
            $issues[] = $this->issue(
                $type === 'formula' ? 'FORMULA_NOT_ALLOWED' : 'SOURCE_CELL_ERROR',
                $field,
                $type === 'formula' ? 'Formula cells cannot be used, including cached results.' : 'The source cell contains an error.',
            );

            return null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) && $type === 'number') {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            $issues[] = $this->issue('INVALID_CELL_VALUE', $field, 'An exact source string is required; floating-point and other non-string values are not accepted.');

            return null;
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            $issues[] = $this->issue('INVALID_TEXT_ENCODING', $field, 'The source cell must contain valid UTF-8 text.');

            return null;
        }

        if (mb_strlen($value, 'UTF-8') > self::MAX_LENGTH) {
            $issues[] = $this->issue('TEXT_TOO_LONG', $field, 'The source cell exceeds the 4096-character safety limit.');

            return null;
        }

        $controlCheck = in_array($field, ['Address', 'DisconnectedNote'], true)
            ? str_replace(["\r", "\n", "\t"], '', $value)
            : $value;
        // Emoji joiners and variation selectors are part of names people really have (a family emoji, ❤️):
        // they are formatting characters, but harmless in free text.
        if (! in_array($field, ['CustomerID', 'MeterNo', 'Phone'], true)) {
            $controlCheck = str_replace(["\u{200D}", "\u{200C}", "\u{FE0F}"], '', $controlCheck);
        }

        if (preg_match('/[\p{Cc}\p{Cf}]/u', $controlCheck) === 1) {
            $issues[] = $this->issue('CONTROL_CHARACTER', $field, 'The source cell contains a prohibited control or formatting character.');

            return null;
        }

        if (in_array($field, ['CustomerID', 'MeterNo', 'Phone'], true)) {
            return $this->normalizeIdentifier($field, $value, $type, $issues);
        }

        if (in_array($field, self::DATE_FIELDS, true)) {
            return $this->normalizeDate($field, $value, $type, $today, $issues);
        }

        if ($field === 'OpeningReading' || $field === 'OpeningArrears') {
            return $this->normalizeDecimal($field, $value, $type, $issues);
        }

        if ($type === 'date') {
            $issues[] = $this->issue('INVALID_CELL_TYPE', $field, 'A date-typed source cell cannot be used as a free-text field.');

            return null;
        }

        $text = $this->trimText($value);

        if ($text !== $value) {
            $issues[] = $this->issue('TEXT_TRIMMED', $field, 'Surrounding whitespace was removed from this text field.', 'warning');
        }

        if ($text === '') {
            return null;
        }

        // The disconnection reason is stored in a 255-character column: shorten it rather than fail the row.
        if ($field === 'DisconnectedReason' && mb_strlen($text, 'UTF-8') > 255) {
            $issues[] = $this->issue('TEXT_SHORTENED', $field, 'The disconnection reason was shortened to 255 characters.', 'warning');
            $text = rtrim(mb_substr($text, 0, 255, 'UTF-8'));
        }

        $limit = match ($field) {
            'Name' => 150,
            'Zone' => 100,
            default => self::MAX_LENGTH,
        };

        if (mb_strlen($text, 'UTF-8') > $limit) {
            $issues[] = $this->issue('TEXT_TOO_LONG', $field, 'The text field exceeds its '.$limit.'-character limit.');

            return null;
        }

        if ($field === 'Status') {
            $status = strtoupper($text);

            if (! in_array($status, ['ACTIVE', 'DISCONNECTED', 'PENDING', 'CLOSED'], true)) {
                $issues[] = $this->issue('INVALID_STATUS', $field, 'Source status must be ACTIVE, DISCONNECTED, PENDING, or CLOSED.');

                return null;
            }

            if ($status !== $text) {
                $issues[] = $this->issue('STATUS_NORMALIZED', $field, 'Source status was converted to uppercase; it does not set customer status.', 'warning');
            }

            return $status;
        }

        return $text;
    }

    /** @param list<ImportIssue> $issues */
    private function normalizeIdentifier(string $field, string $value, string $type, array &$issues): ?string
    {
        if ($type === 'number') {
            if ($field === 'Phone') {
                $issues[] = $this->issue('NUMERIC_PHONE', $field, 'A numeric phone cannot be verified because original leading zeroes cannot be recovered.');

                return null;
            }

            $decimal = $this->parseDecimal($value, true);

            if ($decimal === null || $decimal['negative'] || trim($decimal['fraction'], '0') !== '') {
                $issues[] = $this->issue('INVALID_NUMERIC_IDENTIFIER', $field, 'Numeric identifiers must be exact nonnegative integers within the bounded exponent range.');

                return null;
            }

            if (strlen($decimal['integer']) > 15) {
                $issues[] = $this->issue('NUMERIC_IDENTIFIER_PRECISION', $field, 'Numeric identifiers exceeding 15 digits cannot be trusted for spreadsheet precision.');

                return null;
            }

            $issues[] = $this->issue('NUMERIC_IDENTIFIER_CONVERTED', $field, 'Numeric storage was converted using the exact source token; verify the original identifier and any leading zeroes.', 'warning');

            return $decimal['integer'];
        }

        if ($type !== 'text') {
            $issues[] = $this->issue('INVALID_CELL_TYPE', $field, 'Identifiers and phone numbers require text source storage, except supported numeric identifiers.');

            return null;
        }

        if ($this->trimText($value) !== $value) {
            $issues[] = $this->issue('IDENTIFIER_WHITESPACE', $field, 'Surrounding whitespace must be resolved in the source; this exact-text value was not trimmed.');
        }

        $limit = $field === 'Phone' ? 30 : 50;

        if (mb_strlen($value, 'UTF-8') > $limit) {
            $issues[] = $this->issue('TEXT_TOO_LONG', $field, 'The exact-text field exceeds its '.$limit.'-character limit.');
        }

        // Excel re-saves turn identifiers into "1781431429743.0" or "1,781,432,392,467": the same ID, which
        // used to be imported as a new customer (or a second meter). Read them as the plain number, with a note.
        if ($field !== 'Phone' && preg_match('/\A[0-9]+\.0+\z/', $value) === 1) {
            $issues[] = $this->issue('IDENTIFIER_DECIMAL_DROPPED', $field, 'Read "'.$value.'" as '.strstr($value, '.', true).' (Excel had added ".0").', 'warning');
            $value = (string) strstr($value, '.', true);
        } elseif ($field !== 'Phone' && preg_match('/\A[0-9]{1,3}(?:,[0-9]{3})+\z/', $value) === 1) {
            $issues[] = $this->issue('IDENTIFIER_COMMAS_DROPPED', $field, 'Read "'.$value.'" as '.str_replace(',', '', $value).' (Excel had added thousands commas).', 'warning');
            $value = str_replace(',', '', $value);
        }

        if ($field === 'Phone') {
            // Only a number texts cannot reach is worth a note: "0725 597 104" and "+254 725 597 104" are fine.
            if (preg_match('/\A[0-9]{10}\z/', $value) !== 1 && PhoneNumber::kenyan($value) === null) {
                $issues[] = $this->issue('PHONE_FORMAT', $field, 'This phone is not a Kenyan mobile number texts can reach; it was kept as written.', 'warning');
            }
        } elseif (preg_match('/\A[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)[eE][+-]?[0-9]+\z/', $value) === 1) {
            $issues[] = $this->issue('SCIENTIFIC_TEXT_IDENTIFIER', $field, 'Scientific notation in a text identifier cannot be safely interpreted.');
        }

        return $value;
    }

    /** @param list<ImportIssue> $issues */
    private function normalizeDate(string $field, string $value, string $type, string $today, array &$issues): ?string
    {
        if (! in_array($type, ['text', 'date'], true)
            || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $issues[] = $this->issue('INVALID_DATE', $field, 'A valid, unambiguous ISO calendar date (YYYY-MM-DD) is required.');

            return null;
        }

        if (strcmp($value, $today) > 0) {
            $issues[] = $this->issue('FUTURE_DATE', $field, 'Dates cannot be after today.');

            return null;
        }
        // A mistyped year (2002 for 2022, 1924 for 2024) is still a valid date: say so rather than import it silently.
        if (strcmp($value, '2000-01-01') < 0) {
            $issues[] = $this->issue('OLD_DATE', $field, 'The date '.$value.' is before 2000: check the year.', 'warning');
        }

        return $value;
    }

    /** @param list<ImportIssue> $issues */
    private function normalizeDecimal(string $field, string $value, string $type, array &$issues): ?string
    {
        $reading = $field === 'OpeningReading';
        // Spaces around a typed number ("318.13 ") are not part of it.
        $value = $type === 'text' ? trim($value, " \t\u{00A0}") : $value;
        // Arrears as Excel shows money: "1,234.50", "KES 500", "(250.00)" for a negative. Only for text cells,
        // and only when what is left is still an exact decimal (parsed below as usual).
        if (! $reading && $type === 'text') {
            // (Said on the review: a sheet misread this way became a refundable credit with nothing to show for it.)
            if (preg_match('/\A(?:(?:KES|KSHS?|SH)\.?\s*)?\(.*\)\z/iu', $value) === 1) {
                $issues[] = $this->issue('BRACKETED_CREDIT', $field, 'Brackets are read as minus: the go-live checklist will show these arrears as a credit. Check the sheet meant a credit.', 'warning');
            }
            $value = $this->plainMoney($value);
        }
        $decimal = in_array($type, ['text', 'number'], true) ? $this->parseDecimal($value, $type === 'number') : null;

        if ($decimal === null) {
            $issues[] = $this->issue('INVALID_DECIMAL', $field, 'Not a number the import can read (write it like 1250.50, without letters or symbols).');

            return null;
        }

        if ($reading && $decimal['negative']) {
            $issues[] = $this->issue('NEGATIVE_OPENING_READING', $field, 'The source opening reading must be nonnegative.');

            return null;
        }

        $scale = $reading ? 4 : 2;
        // XML numbers have no declared scale; discard only redundant zeroes, never round.
        $fraction = $type === 'number' ? rtrim($decimal['fraction'], '0') : $decimal['fraction'];

        if (strlen($fraction) > $scale) {
            $issues[] = $this->issue('DECIMAL_PRECISION', $field, 'The source decimal exceeds '.$scale.' fractional places; it was not rounded.');

            return null;
        }

        if (strlen($decimal['integer']) > ($reading ? 8 : 10)) {
            $issues[] = $this->issue('DECIMAL_RANGE', $field, $reading
                ? 'The source opening reading exceeds 99999999.9999.'
                : 'The source opening arrears magnitude exceeds 9999999999.99.');

            return null;
        }

        return ($decimal['negative'] ? '-' : '').$decimal['integer'].'.'.str_pad($fraction, $scale, '0');
    }

    private function plainMoney(string $value): string
    {
        $text = $value; // not trimmed: stray spaces stay an error, as for every other decimal
        $negative = false;
        // The currency first, then the brackets: "KES (300)" as well as "(KES 300)".
        $text = (string) preg_replace('/\A(?:KES|KSHS?|SH)\.?\s*(?=\()/i', '', $text);
        if (preg_match('/\A\((.*)\)\z/u', $text, $match) === 1) {
            [$negative, $text] = [true, trim($match[1])];
        }
        $text = (string) preg_replace('/\A(?:KES|KSHS?|SH)\.?\s*/i', '', $text);
        if (preg_match('/\A-?\d{1,3}(?:,\d{3})+(?:\.\d+)?\z/', $text) === 1) {
            $text = str_replace(',', '', $text);
        }

        return ($negative && ! str_starts_with($text, '-') ? '-' : '').$text;
    }

    /** @return ParsedDecimal|null */
    private function parseDecimal(string $value, bool $allowExponent): ?array
    {
        if (preg_match('/\A([+-]?)([0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE]([+-]?[0-9]+))?\z/', $value, $parts) !== 1
            || (! $allowExponent && isset($parts[3]))) {
            return null;
        }

        // Check exponent text before casting or allocating, even when the coefficient is zero.
        $exponentToken = $parts[3] ?? '0';
        $magnitude = ltrim(ltrim($exponentToken, '+-'), '0');
        $bound = (string) self::MAX_EXPONENT;

        if (strlen($magnitude) > strlen($bound)
            || (strlen($magnitude) === strlen($bound) && strcmp($magnitude, $bound) > 0)) {
            return null;
        }

        $exponent = (int) ($magnitude === '' ? '0' : $magnitude);

        if (str_starts_with($exponentToken, '-')) {
            $exponent = -$exponent;
        }

        $coefficient = explode('.', $parts[2], 2);
        $digits = $coefficient[0].($coefficient[1] ?? '');
        $point = strlen($coefficient[0]) + $exponent;

        if ($point <= 0) {
            $integer = '0';
            $fraction = str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $integer = $digits.str_repeat('0', $point - strlen($digits));
            $fraction = '';
        } else {
            $integer = substr($digits, 0, $point);
            $fraction = substr($digits, $point);
        }

        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;

        return [
            'negative' => $parts[1] === '-' && ($integer !== '0' || trim($fraction, '0') !== ''),
            'integer' => $integer,
            'fraction' => $fraction,
        ];
    }

    /**
     * @param  array<string, ?string>  $normalized
     * @param  list<ImportIssue>  $issues
     */
    private function validateChronology(array $normalized, array &$issues): void
    {
        $connection = $normalized['ConnectionDate'];
        $disconnect = $normalized['DisconnectedDate'];
        $reconnect = $normalized['ReconnectedDate'];

        foreach (['DisconnectedDate' => $disconnect, 'ReconnectedDate' => $reconnect] as $field => $date) {
            if ($connection !== null && $date !== null && strcmp($date, $connection) < 0) {
                $issues[] = $this->issue('DATE_CHRONOLOGY', $field, 'The historical service date cannot precede the source connection date.');
            }
        }

        if ($disconnect !== null && $reconnect !== null && strcmp($reconnect, $disconnect) < 0) {
            $issues[] = $this->issue('DATE_CHRONOLOGY', 'ReconnectedDate', 'The historical reconnection date cannot precede the source disconnection date.');
        }
    }

    private function trimText(string $value): string
    {
        return preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value) ?? $value;
    }

    /** @return ImportIssue */
    private function issue(string $code, string $field, string $message, string $severity = 'error'): array
    {
        return ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => $severity];
    }
}

<?php

namespace App\Imports\Customers;

use Carbon\CarbonImmutable;

/**
 * Normalizes source evidence only; no value here establishes an installation, event, or balance.
 *
 * @phpstan-type ImportIssue array{code: string, field: string, message: string, severity: string}
 * @phpstan-type ParsedDecimal array{negative: bool, integer: string, fraction: string}
 */
final class CustomerImportNormalizer
{
    private const HEADERS = [
        'CustomerID', 'Name', 'MeterNo', 'Phone', 'Zone', 'Address', 'ConnectionDate',
        'OpeningReading', 'OpeningArrears', 'Status', 'DisconnectedDate',
        'DisconnectedReason', 'ReconnectedDate', 'DisconnectedBy', 'DisconnectedNote',
    ];

    private const IDENTITY_FIELDS = ['CustomerID', 'Name', 'Phone'];

    private const DATE_FIELDS = ['ConnectionDate', 'DisconnectedDate', 'ReconnectedDate'];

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
     * @return array{normalized: array<string, ?string>, issues: list<ImportIssue>, deferred: bool}
     */
    public function normalize(array $values, array $types): array
    {
        $normalized = [];
        $issues = [];
        $serviceFields = [];
        $today = CarbonImmutable::today('UTC')->format('Y-m-d');

        foreach (self::HEADERS as $field) {
            $value = $values[$field] ?? null;
            $type = $types[$field] ?? 'text';

            // Presence is not truthiness: zero and rejected source evidence still require review.
            if ((($value !== null && $value !== '') || $type === 'formula' || $type === 'error')
                && ! in_array($field, self::IDENTITY_FIELDS, true)) {
                $serviceFields[] = $field;
            }

            $normalized[$field] = $this->normalizeCell($field, $value, $type, $today, $issues);
        }

        foreach (['CustomerID', 'Name'] as $field) {
            if ($normalized[$field] === null) {
                $issues[] = $this->issue('REQUIRED', $field, 'This source field is required.');
            }
        }

        $this->validateChronology($normalized, $issues);
        $this->deferServiceEvidence($normalized, $serviceFields, $issues);

        return [
            'normalized' => $normalized,
            'issues' => $issues,
            'deferred' => $serviceFields !== [],
        ];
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

        if ($field === 'Phone') {
            if (preg_match('/\A[0-9]{10}\z/', $value) !== 1) {
                $issues[] = $this->issue('PHONE_FORMAT', $field, 'The source phone is not ten digits; it was preserved without padding or reformatting.', 'warning');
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
            $issues[] = $this->issue('FUTURE_DATE', $field, 'Source dates cannot be in the future relative to the current UTC date.');

            return null;
        }

        return $value;
    }

    /** @param list<ImportIssue> $issues */
    private function normalizeDecimal(string $field, string $value, string $type, array &$issues): ?string
    {
        $reading = $field === 'OpeningReading';
        $decimal = in_array($type, ['text', 'number'], true) ? $this->parseDecimal($value, $type === 'number') : null;

        if ($decimal === null) {
            $issues[] = $this->issue('INVALID_DECIMAL', $field, 'A plain decimal is required; only raw numeric cells may use bounded scientific notation.');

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

    /**
     * @param  array<string, ?string>  $normalized
     * @param  list<string>  $serviceFields
     * @param  list<ImportIssue>  $issues
     */
    private function deferServiceEvidence(array $normalized, array $serviceFields, array &$issues): void
    {
        if ($serviceFields === []) {
            return;
        }

        $issues[] = $this->issue('UNVERIFIED_SERVICE_DATA', $serviceFields[0], 'Service and historical evidence remains source-only until a current installation and cutover are verified.', 'deferred');

        if ($normalized['MeterNo'] === null && array_diff($serviceFields, ['MeterNo']) !== []) {
            $issues[] = $this->issue('MISSING_METER', 'MeterNo', 'Service evidence without a verified source meter requires review; no meter or installation was invented.', 'deferred');
        }

        if ($normalized['MeterNo'] !== null && preg_match('/\A0+\z/', $normalized['MeterNo']) === 1) {
            $issues[] = $this->issue('PLACEHOLDER_METER', 'MeterNo', 'An all-zero source meter is a placeholder requiring review.', 'deferred');
        }

        if ($normalized['Address'] === '0') {
            $issues[] = $this->issue('ADDRESS_POLICY_UNRESOLVED', 'Address', 'The source zero address was preserved pending an explicit address policy.', 'deferred');
        }

        if (in_array('OpeningReading', $serviceFields, true)) {
            $issues[] = $this->issue('UNVERIFIED_OPENING_READING', 'OpeningReading', 'A historical opening reading is unverified source evidence, not a current installation baseline.', 'deferred');
        }

        if (in_array('OpeningArrears', $serviceFields, true)) {
            $issues[] = $this->issue('FINANCIAL_DATA_EXCLUDED', 'OpeningArrears', 'Source opening arrears is excluded from financial business writes and does not establish a balance.', 'warning');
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

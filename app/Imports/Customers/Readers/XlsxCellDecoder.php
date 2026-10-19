<?php

namespace App\Imports\Customers\Readers;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use OpenSpout\Common\Helper\Escaper\XLSX;
use RuntimeException;

final readonly class XlsxCellDecoder
{
    private XLSX $escaper;

    /**
     * @param  list<string>  $strings
     * @param  list<bool|string>  $dateStyles
     */
    public function __construct(private ReaderLimits $limits, private array $strings, private array $dateStyles, private bool $dates1904)
    {
        $this->escaper = new XLSX;
    }

    /** @return array{value: ?string, type: string} */
    public function decode(string $type, int $style, ?string $value, ?string $formula, string $inline): array
    {
        foreach ([$value, $formula, $inline] as $raw) {
            if ($raw !== null) {
                $this->limits->checkText($raw);
            }
        }
        if ($formula !== null) {
            return $this->cell('='.$formula, 'formula');
        }
        if ($type === 'inlineStr') {
            return $this->cell($this->escaper->unescape($inline), 'text');
        }
        if (in_array($type, ['e', 'b'], true)) {
            return $this->cell($value, 'error');
        }
        if ($value === null || $value === '') {
            return $this->cell(null, 'text');
        }

        return match ($type) {
            's' => $this->sharedString($value),
            'str' => $this->cell($this->escaper->unescape($value), 'text'),

            'd' => $this->cell($value, $this->validIsoDate($value) ? 'date' : 'error'),
            '', 'n' => $this->numeric($value, $style),
            default => throw new RuntimeException('Unsupported cell type.'),
        };
    }

    /** @return array{value: ?string, type: string} */
    private function sharedString(string $index): array
    {
        if (! preg_match('/^[0-9]{1,9}$/D', $index) || ! array_key_exists((int) $index, $this->strings)) {
            throw new RuntimeException('Invalid shared string index.');
        }

        return $this->cell($this->strings[(int) $index], 'text');
    }

    /** @return array{value: ?string, type: string} */
    private function numeric(string $value, int $style): array
    {
        if (! preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value)) {
            throw new RuntimeException('Invalid numeric token.');
        }
        if (! isset($this->dateStyles[$style]) && $style !== 0) {
            throw new RuntimeException('Invalid style index.');
        }
        // Scientific source tokens stay lossless numbers for the normalizer, regardless of display style.
        if (strpbrk($value, 'eE') !== false) {
            return $this->cell($value, 'number');
        }
        $format = $this->dateStyles[$style] ?? false;
        $isDate = is_string($format) ? $this->customDateFormat($format, $value) : $format;
        if ($isDate) {
            $date = $this->excelDate($value);

            return $this->cell($date ?? $value, $date === null ? 'error' : 'date');
        }

        // In particular, never run identifiers or decimal money through a PHP float.
        return $this->cell($value, 'number');
    }

    private function customDateFormat(string $format, string $value): bool
    {
        $sections = [''];
        $section = 0;
        $quoted = false;
        for ($offset = 0, $length = strlen($format); $offset < $length; $offset++) {
            $char = $format[$offset];
            if ($char === '\\' && $offset + 1 < $length) {
                $sections[$section] .= $char.$format[++$offset];
            } elseif ($char === '"') {
                $quoted = ! $quoted;
                $sections[$section] .= $char;
            } elseif ($char === ';' && ! $quoted) {
                if (++$section > 3) {
                    return false;
                }
                $sections[$section] = '';
            } else {
                $sections[$section] .= $char;
            }
        }
        if ($quoted) {
            return false;
        }
        // The fourth format section describes text, never numeric source cells.
        $sections = array_slice($sections, 0, 3);
        $conditions = [];
        foreach ($sections as $index => $code) {
            $unquoted = preg_replace('/"[^"]*"|\\\\./', '', $code) ?? '';
            if (preg_match('/\[[<>=]/', $unquoted)) {
                if (! preg_match('/\[(<=|>=|<>|=|<|>)([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+))\]/', $unquoted, $condition)) {
                    return false;
                }
                $conditions[$index] = [$condition[1], $condition[2]];
            }
        }
        $selected = null;
        if ($conditions !== []) {
            if (! is_numeric($value) || stripos($value, 'e') !== false) {
                return false;
            }
            foreach ($conditions as $index => [$operator, $threshold]) {
                if (! is_numeric($threshold)) {
                    return false;
                }
                $scale = max(0, strlen(strstr($value, '.') ?: '') - 1, strlen(strstr($threshold, '.') ?: '') - 1);
                $comparison = bccomp($value, $threshold, $scale);
                $matches = match ($operator) {
                    '<' => $comparison < 0, '<=' => $comparison <= 0,
                    '>' => $comparison > 0, '>=' => $comparison >= 0,
                    '=' => $comparison === 0, '<>' => $comparison !== 0,
                };
                if ($matches) {
                    $selected = $index;
                    break;
                }
            }
            if ($selected === null) {
                foreach (array_keys($sections) as $index) {
                    if (! isset($conditions[$index])) {
                        $selected = $index;
                        break;
                    }
                }
            }
        } else {
            $zero = trim(str_replace(['.', '+', '-'], '', $value), '0') === '';
            $negative = str_starts_with($value, '-') && ! $zero;
            $selected = count($sections) === 1 ? 0 : ($negative ? 1 : ($zero && count($sections) >= 3 ? 2 : 0));
        }
        if ($selected === null) {
            return false;
        }
        $code = preg_replace('/"[^"]*"|\\\\./', '', $sections[$selected]) ?? '';
        if (preg_match('/\[(?:h+|m+|s+)\]/i', $code)) {
            return false;
        }
        $code = preg_replace('/\[[^\]]*\]|[_*]./u', '', $code);

        return $code !== null && preg_match('/[ymdhs]/i', $code) === 1;
    }

    private function excelDate(string $value): ?string
    {
        /** @var numeric-string $value The plain numeric XML token was validated before date decoding. */
        $decimal = bcadd($value, '0', 16);
        $maximum = $this->dates1904 ? '2957003.9999999999999999' : '2958465.9999999999999999';
        if (bccomp($decimal, '0', 16) < 0 || bccomp($decimal, $maximum, 16) > 0) {
            return null;
        }
        $day = (int) bcdiv($decimal, '1', 0);
        if (! $this->dates1904 && $day === 60) {
            // Excel's fictitious 1900-02-29 cannot be represented as a real ISO date.
            return null;
        }
        $seconds = (int) bcadd(bcmul(bcsub($decimal, (string) $day, 16), '86400', 16), '0.5', 0);
        $base = $this->dates1904 ? '1904-01-01' : '1899-12-31';
        if (! $this->dates1904 && $day > 60) {
            $day--;
        }
        $date = (new DateTimeImmutable($base, new DateTimeZone('UTC')))->modify('+'.$day.' days')->modify('+'.$seconds.' seconds');
        if ((int) $date->format('Y') > 9999) {
            return null;
        }

        return $date->format($seconds === 0 ? 'Y-m-d' : 'Y-m-d\TH:i:s');
    }

    private function validIsoDate(string $value): bool
    {
        if (! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})?)?$/D', $value)) {
            return false;
        }
        try {
            new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (DateMalformedStringException) {
            return false;
        }
        $errors = DateTimeImmutable::getLastErrors();

        return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
    }

    /** @return array{value: ?string, type: string} */
    private function cell(?string $value, string $type): array
    {
        if ($value !== null) {
            $this->limits->checkText($value);
        }

        return ['value' => $value === '' ? null : $value, 'type' => $type];
    }
}

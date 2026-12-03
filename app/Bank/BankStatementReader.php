<?php

namespace App\Bank;

use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Reads a bank account statement exported as CSV into its lines, exactly (bcmath strings, never floats), and
 * refuses a statement whose running balance does not add up line by line, naming the line.
 *
 * The layout is found by its column names (StatementFormats::LAYOUTS), or through the columns staff chose for
 * the account. Statements start with a few lines about the account, so the header row is looked for in the
 * first 30 lines. Lines come back oldest first, whichever order the bank wrote them in.
 *
 * @phpstan-type Line array{row: int, posted_on: string, value_date: string|null, description: string, reference: string|null, amount: string, balance: string}
 * @phpstan-type Statement array{format: string, lines: list<Line>, opening: string, closing: string, from: string, to: string}
 */
final class BankStatementReader
{
    /** Day first, as Kenyan banks write dates; never month first (5/11 is 5 November). */
    private const DATE_FORMATS = ['d/m/Y', 'd-m-Y', 'd.m.Y', 'Y-m-d', 'Y/m/d', 'd-M-Y', 'd M Y', 'd-M-y', 'd M y', 'd F Y', 'j/n/Y', 'j-n-Y', 'j M Y', 'j-M-Y', 'd/m/y', 'j/n/y'];

    /**
     * @param  array<string, string|null>|null  $mapping  the columns chosen for this account, tried first
     * @return Statement
     *
     * @throws ValidationException naming what is wrong (and the line) when the statement cannot be used
     */
    public function read(string $path, ?array $mapping = null, int $maxRows = 20000): array
    {
        [$format, $columns, $rows] = $this->table($path, $mapping, $maxRows);
        $opening = null;
        $closing = null;
        $lines = [];
        $wrapped = [];
        foreach ($rows as [$row, $cells]) {
            $cell = fn (string $role): string => isset($columns[$role]) ? trim((string) ($cells[$columns[$role]] ?? '')) : '';
            $description = (string) preg_replace('/\s+/', ' ', $cell('description'));
            try {
                $amount = $this->amount($cell('amount'), $cell('debit'), $cell('credit'), isset($columns['amount']));
                $balance = self::money($cell('balance'));
            } catch (InvalidArgumentException $unreadable) {
                throw self::refuse("Line {$row}: ".$unreadable->getMessage());
            }
            $dateText = $cell('date');
            if ($amount === null) {
                // A line that only states a balance: the opening (balance brought forward) or closing one.
                if ($balance !== null && preg_match(StatementFormats::OPENING, $description.' '.$dateText) === 1) {
                    $opening ??= $balance;
                } elseif ($balance !== null && preg_match(StatementFormats::CLOSING, $description.' '.$dateText) === 1) {
                    $closing = $balance;
                } elseif ($dateText === '' && $description !== '' && $lines !== [] && preg_match('/\Atotals?\b/i', $description) !== 1) {
                    // The rest of the line above's description, wrapped onto a row of its own.
                    $wrapped[count($lines) - 1] = trim(($wrapped[count($lines) - 1] ?? '').' '.$description);
                }

                continue;
            }
            $date = $this->date($dateText);
            // A totals row at the foot of the table (money in and out added up, no date): not a line.
            if ($date === null && preg_match('/\Atotals?\b/i', trim($dateText !== '' ? $dateText : $description)) === 1) {
                continue;
            }
            if ($date === null) {
                throw self::refuse("Line {$row}: the date \"".mb_substr($dateText, 0, 40).'" could not be read. Dates are read day first (02/11/2026, 02-Nov-2026 or 2026-11-02).');
            }
            if ($balance === null) {
                throw self::refuse("Line {$row} has no balance. The running balance is needed to check the statement adds up.");
            }
            if (Decimal::compare($amount, '0') === 0) {
                continue;
            }
            $reference = $cell('reference');
            $lines[] = [
                'row' => $row, 'posted_on' => $date, 'value_date' => $this->date($cell('value_date')),
                'description' => mb_substr($description, 0, 1000), 'reference' => $reference !== '' ? mb_substr($reference, 0, 100) : null,
                'amount' => $amount, 'balance' => $balance,
            ];
        }
        if ($lines === []) {
            throw self::refuse('The statement has no money in or out to import.');
        }
        foreach ($wrapped as $index => $text) {
            $line = $lines[$index];
            $lines[$index] = ['row' => $line['row'], 'posted_on' => $line['posted_on'], 'value_date' => $line['value_date'],
                'description' => mb_substr($line['description'].' '.$text, 0, 1000), 'reference' => $line['reference'], 'amount' => $line['amount'], 'balance' => $line['balance']];
        }
        $lines = $this->oldestFirst($lines, $opening);
        $last = $lines[count($lines) - 1];
        // A closing balance the statement states must be the last line's.
        if ($closing !== null && Decimal::compare($closing, $last['balance']) !== 0) {
            throw self::refuse('The statement says it closes at '.Decimal::format($closing).', but its last line (line '.$last['row'].') leaves '.Decimal::format($last['balance']).'. Nothing was imported: export the statement again from the bank.');
        }

        return [
            'format' => $format, 'lines' => $lines,
            'opening' => $opening ?? Decimal::subtract($lines[0]['balance'], $lines[0]['amount']),
            'closing' => $last['balance'],
            'from' => min(array_column($lines, 'posted_on')), 'to' => max(array_column($lines, 'posted_on')),
        ];
    }

    /**
     * The row that is most likely the statement's column names, for staff to choose the columns from when the
     * layout is not one the app knows: the first in the first 30 lines with four or more cells, preferring
     * one that names a date.
     *
     * @return list<string>
     */
    public function headerCandidates(string $path): array
    {
        $fallback = [];
        foreach ($this->records($path, 30) as [, $cells]) {
            $filled = array_values(array_filter($cells, fn (string $cell): bool => $cell !== ''));
            if (count($filled) < 4) {
                continue;
            }
            if (array_filter($filled, fn (string $cell): bool => str_contains(strtolower($cell), 'date')) !== []) {
                return $filled;
            }
            $fallback = $fallback === [] ? $filled : $fallback;
        }

        return $fallback;
    }

    /**
     * The statement's layout, its columns (role => index) and the rows after the header.
     *
     * @param  array<string, string|null>|null  $mapping
     * @return array{0: string, 1: array<string, int>, 2: list<array{0: int, 1: list<string>}>}
     */
    private function table(string $path, ?array $mapping, int $maxRows): array
    {
        $layouts = StatementFormats::LAYOUTS;
        if ($mapping !== null && StatementFormats::complete($mapping)) {
            $layouts = ['custom' => array_filter($mapping, fn ($label): bool => trim((string) $label) !== '')] + $layouts;
        }
        $format = null;
        $columns = [];
        $rows = [];
        foreach ($this->records($path) as [$row, $cells]) {
            if ($format === null) {
                $keys = array_map(StatementFormats::key(...), $cells);
                foreach ($layouts as $name => $layout) {
                    $found = [];
                    foreach ($layout as $role => $label) {
                        $index = array_search(StatementFormats::key((string) $label), $keys, true);
                        if ($index === false) {
                            continue 2;
                        }
                        $found[$role] = (int) $index;
                    }
                    [$format, $columns] = [(string) $name, $found];
                    break;
                }
                if ($format === null && $row >= 30) {
                    break;
                }

                continue;
            }
            if (array_filter($cells, fn (string $cell): bool => $cell !== '') === []) {
                continue;
            }
            if (count($rows) >= $maxRows) {
                throw self::refuse("The statement has more than {$maxRows} lines. Export a shorter period.");
            }
            $rows[] = [$row, $cells];
        }
        if ($format === null) {
            throw ValidationException::withMessages(['statement' => $mapping !== null && StatementFormats::complete($mapping)
                ? 'The columns chosen for this account are not all in this file. Check the columns below and import it again.'
                : 'This statement\'s layout is not one the app knows. Choose its columns below (once for this account), then import it again.']);
        }

        return [$format, $columns, $rows];
    }

    /**
     * The file's records, each with its line number (as a spreadsheet shows it) and trimmed cells.
     *
     * @return \Generator<int, array{0: int, 1: list<string>}>
     */
    private function records(string $path, ?int $limit = null): \Generator
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw self::refuse('The file could not be opened. Upload it again.');
        }
        try {
            $first = (string) fgets($handle);
            rewind($handle);
            $delimiter = collect([',', ';', "\t"])->sortByDesc(fn (string $d): int => substr_count($first, $d))->first();
            $row = 0;
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $row++;
                if ($limit !== null && $row > $limit) {
                    return;
                }
                yield [$row, array_map(fn ($cell): string => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell)), $cells)];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The line's amount, money in positive: from a signed amount column, or credit less debit. Null when the
     * line has none (a balance line, a wrapped description).
     */
    private function amount(string $amount, string $debit, string $credit, bool $signed): ?string
    {
        if ($signed) {
            return self::money($amount);
        }
        $out = self::money($debit);
        $in = self::money($credit);
        if ($out === null && $in === null) {
            return null;
        }

        // Some exports write money out as a negative number in the debit column: it is money out either way.
        return Decimal::subtract($in ?? '0', ltrim($out ?? '0', '-'));
    }

    /**
     * An amount as a bank writes it: "1,250.00", "KES 1,250.00", "-1,250.00", "(1,250.00)", "1,250.00 DR",
     * "1,250.00-". Null when empty.
     *
     * @throws InvalidArgumentException when it is not an amount
     */
    public static function money(string $cell): ?string
    {
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $cell));
        if ($text === '' || $text === '-' || $text === '--') {
            return null;
        }
        $negative = false;
        if (preg_match('/\A\((.*)\)\z/', $text, $m) === 1) {
            [$negative, $text] = [true, trim($m[1])];
        }
        if (preg_match('/\A(.*?)\s*(CR|DR)\.?\z/i', $text, $m) === 1) {
            [$negative, $text] = [$negative || strtoupper($m[2]) === 'DR', trim($m[1])];
        }
        if (preg_match('/\A(.*\d)\s*-\z/', $text, $m) === 1) {
            [$negative, $text] = [true, $m[1]];
        }
        if (preg_match('/\A([+-])\s*(.*)\z/', $text, $m) === 1) {
            [$negative, $text] = [$negative || $m[1] === '-', $m[2]];
        }
        $value = Decimal::fromMoneyInput($text);
        if ($value === null) {
            throw new InvalidArgumentException('"'.mb_substr($cell, 0, 40).'" is not an amount.');
        }

        return $negative && Decimal::compare($value, '0') !== 0 ? Decimal::subtract('0', $value) : $value;
    }

    /** A statement date (any time after it is dropped) as Y-m-d, or null. */
    private function date(string $value): ?string
    {
        $value = trim((string) preg_replace('/[T\s]+\d{1,2}:\d{2}(?::\d{2})?(?:\.\d+)?\s*(?:[AP]M)?\z/i', '', trim($value)));
        if ($value === '') {
            return null;
        }
        foreach (self::DATE_FORMATS as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $value, BusinessDate::timezone());
            } catch (Throwable) {
                continue;
            }
            // Only an exact reading: "31/02/2026" must not roll over into March.
            if ($parsed !== null && strcasecmp($parsed->format($format), $value) === 0) {
                return $parsed->toDateString();
            }
        }

        return null;
    }

    /**
     * The lines oldest first, after checking every running balance follows from the one before: refused at the
     * first line that does not, so a statement edited by hand or cut short is never imported.
     *
     * @param  non-empty-list<Line>  $lines
     * @return non-empty-list<Line>
     */
    private function oldestFirst(array $lines, ?string $opening): array
    {
        $dates = array_column($lines, 'posted_on');
        $rising = $falling = false;
        for ($i = 1; $i < count($dates); $i++) {
            $rising = $rising || $dates[$i] > $dates[$i - 1];
            $falling = $falling || $dates[$i] < $dates[$i - 1];
        }
        // Newest first (Family Bank, some others): reversed. All on one day: whichever order adds up.
        $orders = $falling && ! $rising ? [array_reverse($lines)] : ($rising ? [$lines] : [$lines, array_reverse($lines)]);
        $problem = null;
        foreach ($orders as $order) {
            $found = $this->balanceProblem($order, $opening);
            if ($found === null) {
                return $order;
            }
            $problem ??= $found;
        }

        throw self::refuse($problem.' The statement does not add up, so nothing was imported. Export it again from the bank, or check that line.');
    }

    /** @param  non-empty-list<Line>  $lines */
    private function balanceProblem(array $lines, ?string $opening): ?string
    {
        $previous = $opening ?? Decimal::subtract($lines[0]['balance'], $lines[0]['amount']);
        foreach ($lines as $line) {
            $expected = Decimal::add($previous, $line['amount']);
            if (Decimal::compare($expected, $line['balance']) !== 0) {
                return 'Line '.$line['row'].' ('.CarbonImmutable::parse($line['posted_on'])->format('j M Y').'): the balance is '.Decimal::format($line['balance'])
                    .', but '.Decimal::format($previous).(str_starts_with($line['amount'], '-') ? ' less '.Decimal::format(ltrim($line['amount'], '-')) : ' plus '.Decimal::format($line['amount']))
                    .' is '.Decimal::format($expected).'.';
            }
            $previous = $line['balance'];
        }

        return null;
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['statement' => $message]);
    }
}

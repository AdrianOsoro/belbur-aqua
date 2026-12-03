<?php

namespace App\Mpesa;

use App\Support\BusinessDate;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * The PHP reference for a pair of uploads. Each source is identified by its position on the form and the
 * CSV reader's record number. A disagreement has no chosen amount until the office checks the sources.
 *
 * @phpstan-type Credit array{row:int,receipt:string,amount:string,paid_at:CarbonImmutable,payer:?string,account:?string}
 * @phpstan-type Reversal array{row:int,receipt:string,amount:?string}
 * @phpstan-type Source array{file:int,row:int,kind:string,amount:?string}
 */
final class OverlappingStatements
{
    /** @var list<array{file:int,row:int,receipt:string,amount:string,paid_at:CarbonImmutable,payer:?string,account:?string}> */
    public array $rows = [];

    /** @var list<Reversal> */
    public array $reversals = [];

    /** @var list<array{string,string}> */
    public array $ranges = [];

    /** @var array<string,true> */
    public array $conflicts = [];

    /** @var list<array{receipt:string,sources:list<Source>}> */
    public array $overlaps = [];

    /** @var list<array{receipt:string,different_amounts:bool,reversal:bool,repeated_in_file:bool,sources:list<Source>}> */
    public array $review = [];

    /**
     * @param  list<string>  $paths
     * @param  list<array{rows:list<Credit>,reversals:list<Reversal>}>  $statements
     */
    public function __construct(public readonly array $paths, array $statements)
    {
        $groups = [];
        foreach ($statements as $index => $statement) {
            $days = [];
            foreach ($statement['rows'] as $row) {
                $days[] = $row['paid_at']->setTimezone(BusinessDate::timezone())->toDateString();
                $groups[$row['receipt']]['credits'][] = [$index, $row];
            }
            if ($days !== []) {
                $this->ranges[] = [min($days), max($days)];
            }
            foreach ($statement['reversals'] as $row) {
                $groups[$row['receipt']]['reversals'][] = [$index, $row];
            }
        }
        foreach ($groups as $code => $group) {
            $credits = $group['credits'] ?? [];
            $reversals = $group['reversals'] ?? [];
            $both = count(array_unique(array_column($credits, 0))) > 1;
            $amounts = [];
            $sources = [];
            foreach ($credits as [$index, $row]) {
                $amounts[Decimal::normalize($row['amount'], 2)] = true;
                $sources[] = ['file' => $index + 1, 'row' => $row['row'], 'kind' => 'credit', 'amount' => $row['amount']];
            }
            foreach ($reversals as [$index, $row]) {
                $sources[] = ['file' => $index + 1, 'row' => $row['row'], 'kind' => 'reversal', 'amount' => $row['amount']];
                $this->reversals[] = $row;
            }
            $different = $both && count($amounts) > 1;
            $repeatedInFile = $both && count($credits) > 2;
            if ($different || $repeatedInFile || $reversals !== []) {
                $this->review[] = ['receipt' => (string) $code, 'different_amounts' => $different, 'reversal' => $reversals !== [], 'repeated_in_file' => $repeatedInFile, 'sources' => $sources];
            } elseif ($both) {
                $this->overlaps[] = ['receipt' => (string) $code, 'sources' => $sources];
            }
            if ($different) {
                $this->conflicts[$code] = true;

                continue;
            }
            foreach ($both ? array_slice($credits, 0, 1) : $credits as [$index, $row]) {
                $this->rows[] = $row + ['file' => $index + 1];
            }
        }
    }
}

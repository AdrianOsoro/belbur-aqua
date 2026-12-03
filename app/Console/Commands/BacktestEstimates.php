<?php

namespace App\Console\Commands;

use App\Services\EstimateBacktest;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class BacktestEstimates extends Command
{
    protected $signature = 'billing:backtest-estimates {month : Billing month, YYYY-MM}';

    protected $description = 'Compare historical actual meter readings with the estimates staff would preview';

    public function handle(EstimateBacktest $backtest): int
    {
        $month = (string) $this->argument('month');
        if (preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/', $month) !== 1) {
            $this->error('Choose a billing month in YYYY-MM format.');

            return self::INVALID;
        }
        $result = $backtest->run(CarbonImmutable::parse($month.'-01'));
        $rows = $result['samples'];
        $this->info(sprintf('%s — %d actual %s scored, %d skipped.', $month, count($rows), count($rows) === 1 ? 'reading' : 'readings', array_sum($result['skipped'])));
        foreach ($result['skipped'] as $reason => $count) {
            $this->line("$count skipped — $reason");
        }
        if ($rows === []) {
            return self::SUCCESS;
        }
        $this->line('Errors are estimated minus actual in m³. Positive means overestimated.');
        $this->line('Median error '.$this->median(array_column($rows, 'error')).' m³. Median absolute error '.$this->median(array_column($rows, 'absolute')).' m³.');
        $zones = [];
        foreach ($rows as $row) {
            $zones[$row['zone']][] = $row['error'];
        }
        ksort($zones);
        $summary = [];
        foreach ($zones as $zone => $errors) {
            $summary[] = [$zone, count($errors), $this->median($errors)];
        }
        $this->table(['Zone', 'Samples', 'Median signed error (m³)'], $summary);
        usort($rows, fn ($a, $b) => Decimal::compare($b['absolute'], $a['absolute'], 4) ?: strcmp($a['reference'], $b['reference']));
        $this->table(['Largest misses', 'Zone', 'Actual dial (m³)', 'Estimated dial (m³)', 'Error (m³)'],
            array_map(fn ($r) => [$r['reference'], $r['zone'], $r['actual'], $r['estimate'], $r['error']], array_slice($rows, 0, 10)));

        return self::SUCCESS;
    }

    /** @param non-empty-list<string> $values */
    private function median(array $values): string
    {
        usort($values, fn ($a, $b) => Decimal::compare($a, $b, 4));
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? Decimal::normalize($values[$middle], 5) : bcdiv(Decimal::add($values[$middle - 1], $values[$middle], 4), '2', 5);
    }
}

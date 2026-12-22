<?php

namespace App\Services;

use App\Queries\AllocationCheckExport;
use App\Support\BusinessDate;
use App\Support\RustTool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Has allocation-checker (belbur-aqua-rust) replay every customer's payments and how they were spread over the
 * charges, nightly, and keeps what it found in allocation_check_findings for the data health page
 * (Integrity\AllocationCheckerFindings): an allocation whose logged history does not add up, a payment or charge
 * that held more than it should, or an oldest-first step the order (PaymentService::eligibleCharges()) would not
 * have made. Only reads: no allocation changes.
 *
 * Optional: without the binary (config billing.allocation_checker_binary) it does nothing and says so.
 */
final class AllocationCheckService
{
    public const KINDS = ['history', 'over_allocated', 'reversed_payment', 'older_payment', 'charge_ahead', 'amount', 'not_fifo_charge'];

    private const CHARGES = ['bill_id', 'reconnection_request_id', 'account_adjustment_id', 'service_fee_id'];

    public function __construct(private readonly AllocationCheckExport $export) {}

    public function binary(): string
    {
        return $this->tool()->binary;
    }

    public function installed(): bool
    {
        return $this->tool()->installed();
    }

    private function tool(): RustTool
    {
        return RustTool::configured('allocation-checker', 'billing.allocation_checker_binary');
    }

    /** @return array{customers: int, steps: int, found: int, skipped: int}|null null when allocation-checker is not installed */
    public function run(): ?array
    {
        if (! $this->installed()) {
            return null;
        }
        $report = $this->tool()->reportOnFile(fn ($stream) => $this->export->write($stream), 600);

        return $this->keep($report);
    }

    /**
     * Replace what was found with this report's findings. Every field is checked first: a report this app cannot
     * read is refused whole and the last good findings stay. Customers, payments and allocations gone since the
     * export are skipped.
     *
     * @param  array<mixed>  $report
     * @return array{customers: int, steps: int, found: int, skipped: int}
     */
    public function keep(array $report): array
    {
        $refuse = fn (string $why) => throw new RuntimeException('allocation-checker gave a report this app cannot read: '.$why.'.');
        if (($report['format'] ?? null) !== AllocationCheckExport::FORMAT) {
            $refuse('format '.json_encode($report['format'] ?? null));
        }
        foreach (['customers_checked', 'steps_checked'] as $count) {
            is_int($report[$count] ?? null) && $report[$count] >= 0 || $refuse($count);
        }
        foreach (['skipped', 'findings'] as $list) {
            is_array($report[$list] ?? null) && array_is_list($report[$list]) || $refuse($list);
        }
        $skipped = 0;
        foreach ($report['skipped'] as $entry) {
            is_array($entry) && is_string($entry['reason'] ?? null) && is_int($entry['count'] ?? null) && $entry['count'] >= 0 || $refuse('skipped');
            $skipped += $entry['count'];
        }
        $id = fn (mixed $value): bool => $value === null || (is_int($value) && $value > 0);
        $rows = [];
        foreach ($report['findings'] as $i => $f) {
            $where = 'finding '.($i + 1);
            is_array($f) && is_int($f['customer_id'] ?? null) && in_array($f['kind'] ?? null, self::KINDS, true) || $refuse($where);
            $id($f['payment_id'] ?? null) && $id($f['allocation_id'] ?? null) || $refuse($where);
            is_string($f['detail'] ?? null) && trim($f['detail']) !== '' || $refuse($where);
            is_string($f['at'] ?? null) || $refuse($where);
            $charge = $f['charge'] ?? null;
            $charge === null || (is_array($charge) && in_array($charge['type'] ?? null, self::CHARGES, true) && is_int($charge['id'] ?? null)) || $refuse($where);
            $at = null;
            if ($f['at'] !== '') {
                try {
                    $at = CarbonImmutable::parse($f['at'])->utc();
                } catch (\Throwable) {
                    $refuse($where);
                }
            }
            $rows[] = ['customer_id' => $f['customer_id'], 'kind' => $f['kind'], 'payment_id' => $f['payment_id'] ?? null,
                'payment_allocation_id' => $f['allocation_id'] ?? null, 'charge_type' => $charge['type'] ?? null, 'charge_id' => $charge['id'] ?? null,
                'happened_at' => $at, 'detail' => mb_substr($f['detail'], 0, 2000)];
        }

        return DB::transaction(function () use ($rows, $report, $skipped) {
            DB::table('allocation_check_findings')->delete();
            $exists = fn (string $table, array $ids) => DB::table($table)->whereIn('id', array_values(array_unique(array_filter($ids))))->pluck('id')->flip();
            $customers = $exists('customers', array_column($rows, 'customer_id'));
            $payments = $exists('payments', array_column($rows, 'payment_id'));
            $allocations = $exists('payment_allocations', array_column($rows, 'payment_allocation_id'));
            $now = BusinessDate::instant(BusinessDate::now());
            $kept = 0;
            foreach ($rows as $row) {
                if (! $customers->has($row['customer_id']) || ($row['payment_id'] !== null && ! $payments->has($row['payment_id']))
                    || ($row['payment_allocation_id'] !== null && ! $allocations->has($row['payment_allocation_id']))) {
                    continue;
                }
                DB::table('allocation_check_findings')->insert($row + ['found_at' => $now]);
                $kept++;
            }

            return ['customers' => $report['customers_checked'], 'steps' => $report['steps_checked'], 'found' => $kept, 'skipped' => $skipped];
        });
    }
}

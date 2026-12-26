<?php

namespace App\Imports\Customers;

use App\Models\CustomerImportResult;
use App\Support\Decimal;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * How the billing workbook makes up a customer's balance, for the go-live checklist: from the reconciliation kept
 * beside the upload that created the customer (GoLivePreparation). Shown where the import left the balance blank,
 * because the two calculations disagree and someone has to decide.
 *
 * Before this the checklist said only "not given", and two credits were typed from the Sheet's Arrears column,
 * which is the balance before the latest bill (24 Dec 2026: KES 1,255.98 too much credit).
 */
final class SheetBalances
{
    /**
     * @param  list<string>  $legacyIds
     * @return array<string, array{month: string, arrears: string|null, bill: string|null, paid: string|null, sheet: string|null, calculated: string|null}>
     */
    public function for(array $legacyIds): array
    {
        if ($legacyIds === []) {
            return [];
        }
        $batches = CustomerImportResult::query()->whereIn('legacy_customer_id', $legacyIds)->where('outcome', CustomerImportResult::CREATED)
            ->orderBy('id')->pluck('batch_id', 'legacy_customer_id')->all();
        $disk = Storage::disk('customer-imports');
        $found = [];
        foreach (array_unique($batches) as $batchId) {
            // (Only an uploaded workbook has one; a CSV made by go-live:prepare left it on that computer.)
            $stream = $disk->exists($batchId.'/reconciliation.csv') ? $disk->readStream($batchId.'/reconciliation.csv') : null;
            if ($stream === null) {
                continue;
            }
            $headers = fgetcsv($stream, null, ',', '"', '') ?: [];
            while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if (count($values) !== count($headers)) {
                    continue;
                }
                $row = array_combine(array_map('strval', $headers), array_map('strval', $values));
                $id = $row['CustomerID'] ?? '';
                if (($batches[$id] ?? null) !== $batchId) {
                    continue;
                }
                $found[$id] = [
                    'month' => $row['LatestReadingMonth'] ?? '',
                    'arrears' => $this->amount($row['LastBillArrears'] ?? ''),
                    'bill' => $this->amount($row['LastBill'] ?? ''),
                    'paid' => $this->amount($row['LastBillPaid'] ?? ''),
                    'sheet' => $this->amount($row['SheetRunningBalance'] ?? ''),
                    'calculated' => $this->amount($row['CalculatedBalance'] ?? ''),
                ];
            }
            fclose($stream);
        }

        return $found;
    }

    private function amount(string $value): ?string
    {
        try {
            return trim($value) === '' ? null : Decimal::normalize(trim($value), 2);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

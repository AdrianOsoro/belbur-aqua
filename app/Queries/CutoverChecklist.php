<?php

namespace App\Queries;

use App\Models\Customer;
use App\Models\CustomerImportRow;
use App\Models\CutoverEvent;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Go-live progress for customers migrated from the spreadsheet (those with a legacy CustomerID). */
final class CutoverChecklist
{
    /** @return array{customers: int, readings: int, readings_verified: int, balances_confirmed: int} */
    public function progress(): array
    {
        $imported = Customer::query()->whereNotNull('legacy_customer_id');

        return [
            'customers' => (clone $imported)->count(),
            'readings' => $this->activeInstallations()->count(),
            'readings_verified' => $this->activeInstallations()
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('cutover_events')
                    ->whereColumn('cutover_events.meter_installation_id', 'meter_installations.id')
                    ->where('cutover_events.type', CutoverEvent::OPENING_READING))->count(),
            'balances_confirmed' => CutoverEvent::query()->where('type', CutoverEvent::OPENING_BALANCE)
                ->whereIn('customer_id', (clone $imported)->select('id'))->count(),
        ];
    }

    /**
     * Imported customers with their active meter, verification events and spreadsheet arrears.
     *
     * @return LengthAwarePaginator<int, Customer>
     */
    public function page(bool $pendingOnly = true, string $search = '', int $perPage = 25): LengthAwarePaginator
    {
        $customers = Customer::query()->whereNotNull('legacy_customer_id')
            ->with(['connections.meterInstallations' => fn ($query) => $query->whereNull('removed_at')->with('meter')])
            ->orderBy('name');
        if (($search = trim($search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $customers->where(fn (Builder $query) => $query->where('name', 'ilike', $like)
                ->orWhere('customer_number', 'ilike', $like)->orWhere('legacy_customer_id', 'ilike', $like));
        }
        if ($pendingOnly) {
            $customers->where(fn (Builder $query) => $query
                ->whereDoesntHave('cutoverEvents', fn ($query) => $query->where('type', CutoverEvent::OPENING_BALANCE))
                ->orWhereHas('connections.meterInstallations', fn ($query) => $query->whereNull('removed_at')
                    ->whereDoesntHave('cutoverEvents', fn ($query) => $query->where('type', CutoverEvent::OPENING_READING))));
        }

        $page = $customers->paginate($perPage, pageName: 'cutoverPage');
        $customerIds = $page->getCollection()->modelKeys();
        $events = CutoverEvent::query()->whereIn('customer_id', $customerIds)->get();
        $legacyIds = $page->getCollection()->map(fn (Customer $customer): string => (string) $customer->legacy_customer_id)->values()->all();
        $arrears = $this->sourceArrears($legacyIds);

        $page->getCollection()->each(function (Customer $customer) use ($events, $arrears): void {
            $customer->setAttribute('opening_balance_event', $events->first(fn ($event) => $event->customer_id === $customer->id && $event->type === CutoverEvent::OPENING_BALANCE));
            $customer->setAttribute('verified_installation_ids', $events->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_READING)->pluck('meter_installation_id')->all());
            $customer->setAttribute('source_arrears', $arrears[$customer->legacy_customer_id] ?? null);
        });

        return $page;
    }

    private function activeInstallations(): QueryBuilder
    {
        return DB::table('meter_installations')
            ->join('connections', 'connections.id', '=', 'meter_installations.connection_id')
            ->join('customers', 'customers.id', '=', 'connections.customer_id')
            ->whereNotNull('customers.legacy_customer_id')
            ->whereNull('meter_installations.removed_at');
    }

    /**
     * The spreadsheet OpeningArrears for each legacy ID, from its most recent upload.
     *
     * @param  array<int, string>  $legacyIds
     * @return array<string, string|null>
     */
    private function sourceArrears(array $legacyIds): array
    {
        if ($legacyIds === []) {
            return [];
        }
        $arrears = [];
        CustomerImportRow::query()
            ->join('customer_import_batches', 'customer_import_batches.id', '=', 'customer_import_rows.batch_id')
            ->where('customer_import_batches.status', 'PREVIEWED')
            ->whereIn('customer_import_rows.legacy_customer_id', $legacyIds)
            ->orderBy('customer_import_batches.created_at')
            ->get(['customer_import_rows.legacy_customer_id', 'customer_import_rows.normalized_values'])
            ->each(function (CustomerImportRow $row) use (&$arrears): void {
                $arrears[(string) $row->legacy_customer_id] = $row->normalized_values['OpeningArrears'] ?? null;
            });

        return $arrears;
    }
}

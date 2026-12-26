<?php

namespace App\Health\Checks\Issues;

use App\Health\Check;
use App\Models\CutoverEvent;
use App\Queries\CutoverChecklist;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class GoLiveIncomplete extends Check
{
    public function key(): string
    {
        return 'go_live_incomplete';
    }

    public function label(): string
    {
        return 'Go-live steps not done';
    }

    public function description(): string
    {
        return 'Customers imported from the spreadsheet whose opening reading or opening balance has not been confirmed, or who have no meter yet.';
    }

    public function guidance(): string
    {
        return 'Finish them on the Go-live checklist; most can be confirmed together with "Confirm what matches the spreadsheet".';
    }

    public function query(): Builder
    {
        $balance = fn (Builder $q) => $q->selectRaw('1')->from('cutover_events as e')
            ->whereColumn('e.customer_id', 'customer.id')->where('e.type', CutoverEvent::OPENING_BALANCE);
        $unverified = fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as i')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->whereColumn('c.customer_id', 'customer.id')->whereNull('i.removed_at')
            // A meter fitted to replace another was set up by staff after go-live, not imported: nothing to verify.
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('meter_installations as replaced')
                ->whereColumn('replaced.connection_id', 'i.connection_id')->whereNotNull('replaced.removed_at'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('cutover_events as e')
                ->whereColumn('e.meter_installation_id', 'i.id')->where('e.type', 'OPENING_READING'))
            // Only connections the import created, as on the checklist (staff-added ones can never be verified).
            ->tap(fn (Builder $q) => CutoverChecklist::onlyImportedConnections($q, 'i'));
        // Still to be given a meter, as the checklist counts them.
        $meterless = array_keys(array_filter(app(CutoverChecklist::class)->withoutMeter(), fn (array $info): bool => $info['active']));
        $query = DB::table('customers as customer')->whereNotNull('customer.legacy_customer_id')
            ->where(fn (Builder $q) => $q->whereNotExists($balance)->orWhereExists($unverified)->orWhereIn('customer.id', $meterless));
        $balanceDone = "EXISTS (SELECT 1 FROM cutover_events e WHERE e.customer_id = customer.id AND e.type = 'OPENING_BALANCE')";

        return $this->columns($query, 'customer.id', 'customer.customer_number', 'NULL', 'Imported customer with go-live steps left.',
            "'Every go-live step done'",
            "CASE WHEN NOT {$balanceDone} THEN 'Opening balance not confirmed'
                WHEN NOT EXISTS (SELECT 1 FROM connections c WHERE c.customer_id = customer.id) THEN 'No meter yet'
                ELSE 'Opening reading not verified' END");
    }

    /** @return array{label: string, url: string} */
    public function link(object $finding): array
    {
        return ['label' => 'Go-live checklist', 'url' => route('admin.customers.cutover')];
    }
}

<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ServiceInterruption;
use App\Models\User;
use App\Models\Zone;
use App\Support\ActivityLog;
use App\Support\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Keeps the zones list: add, rename, reorder and merge spelling variants. Administrators only. */
class ZoneService
{
    public function create(string $name, User $actor): Zone
    {
        return DB::transaction(function () use ($name, $actor) {
            Staff::admin($actor);
            $name = $this->validName($name);

            return Zone::query()->create(['name' => $name, 'sort_order' => ((int) Zone::query()->max('sort_order')) + 10]);
        });
    }

    /** Rename a zone; every connection in it follows (foreign key ON UPDATE CASCADE). */
    public function rename(Zone $zone, string $name, User $actor): Zone
    {
        return DB::transaction(function () use ($zone, $name, $actor) {
            Staff::admin($actor);
            $zone = Zone::query()->lockForUpdate()->findOrFail($zone->id);
            $name = $this->validName($name, $zone->id);
            $old = $zone->name;
            $zone->update(['name' => $name]);
            $this->renameInInterruptions($old, $name);

            return $zone;
        });
    }

    /**
     * Interruptions name their zones; connections follow a rename by foreign key, these do not. Without
     * this an open outage in a renamed zone texted nobody when supply was restored.
     */
    private function renameInInterruptions(string $old, string $new): void
    {
        ServiceInterruption::query()->whereNull('ended_at')->get()
            ->filter(fn (ServiceInterruption $interruption) => in_array($old, $interruption->zones, true))
            ->each(function (ServiceInterruption $interruption) use ($old, $new): void {
                $interruption->update(['zones' => array_values(array_unique(array_map(fn (string $zone) => $zone === $old ? $new : $zone, $interruption->zones)))]);
            });
    }

    /** Move every connection of $from into $into, then remove $from. */
    public function merge(Zone $from, Zone $into, User $actor): int
    {
        if ($from->id === $into->id) {
            throw ValidationException::withMessages(['mergeInto' => 'Choose a different zone to merge into.']);
        }

        return DB::transaction(function () use ($from, $into, $actor) {
            Staff::admin($actor);
            $zones = Zone::query()->whereIn('id', [$from->id, $into->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $zones->get($from->id) ?? throw ValidationException::withMessages(['mergeInto' => 'That zone no longer exists.']);
            $into = $zones->get($into->id) ?? throw ValidationException::withMessages(['mergeInto' => 'That zone no longer exists.']);
            // Query-builder update: the model hook would re-match the name, which is not needed here.
            $moved = Connection::query()->toBase()->where('zone', $from->name)->update(['zone' => $into->name, 'updated_at' => now()]);
            // Jobs keep their zone by name (a restricting foreign key): left behind, the delete failed with a 500.
            DB::table('work_orders')->where('zone', $from->name)->update(['zone' => $into->name, 'updated_at' => now()]);
            $from->delete();
            $this->renameInInterruptions($from->name, $into->name);
            ActivityLog::record('merged', $into, ['zone' => [$from->name, $into->name]], "Zone {$from->name} merged into {$into->name} ({$moved} connections)");

            return $moved;
        });
    }

    /** @param  list<int>  $orderedIds */
    public function reorder(array $orderedIds, User $actor): void
    {
        DB::transaction(function () use ($orderedIds, $actor) {
            Staff::admin($actor);
            foreach ($orderedIds as $position => $id) {
                Zone::query()->whereKey($id)->update(['sort_order' => ($position + 1) * 10]);
            }
        });
    }

    public function delete(Zone $zone, User $actor): void
    {
        DB::transaction(function () use ($zone, $actor) {
            Staff::admin($actor);
            $zone = Zone::query()->lockForUpdate()->findOrFail($zone->id);
            if (Connection::query()->where('zone', $zone->name)->exists()) {
                throw ValidationException::withMessages(['zone' => 'Connections are still in '.$zone->name.'. Merge it into another zone instead.']);
            }
            if (DB::table('work_orders')->where('zone', $zone->name)->exists()) {
                throw ValidationException::withMessages(['zone' => 'Jobs are recorded in '.$zone->name.'. Merge it into another zone instead.']);
            }
            $zone->delete();
        });
    }

    private function validName(string $name, ?int $ignoreId = null): string
    {
        $name = Zone::clean($name);
        if ($name === null || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['zoneName' => 'Enter a zone name of up to 100 characters.']);
        }
        $clash = Zone::query()->whereRaw('LOWER(name) = LOWER(?)', [$name])->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists();
        if ($clash) {
            throw ValidationException::withMessages(['zoneName' => 'There is already a zone called '.$name.'. Merge into it instead.']);
        }

        return $name;
    }
}

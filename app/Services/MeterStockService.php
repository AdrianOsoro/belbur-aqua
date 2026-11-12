<?php

namespace App\Services;

use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Support\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The meters Belbur owns: adding new ones to stock and changing the status of those not installed. */
class MeterStockService
{
    /** @return array{added: list<string>, skipped: list<string>} */
    public function addToStock(string $numbers, User $actor, ?string $notes = null): array
    {
        $list = collect(preg_split('/[\s,;]+/', $numbers) ?: [])->map(fn ($n) => trim((string) $n))->filter()->unique()->values();
        if ($list->isEmpty()) {
            throw ValidationException::withMessages(['newMeters' => 'Enter one or more meter numbers.']);
        }
        if ($list->contains(fn ($n) => mb_strlen($n) > 50)) {
            throw ValidationException::withMessages(['newMeters' => 'A meter number can be at most 50 characters.']);
        }

        return DB::transaction(function () use ($list, $actor, $notes) {
            $actor = Staff::admin($actor);
            $existing = Meter::query()->whereIn('meter_number', $list->all())->pluck('meter_number')->all();
            $added = [];
            foreach ($list as $number) {
                if (in_array($number, $existing, true)) {
                    continue;
                }
                Meter::query()->create(['meter_number' => $number, 'status' => 'AVAILABLE', 'notes' => filled($notes) ? trim((string) $notes) : null]);
                $added[] = $number;
            }

            return ['added' => $added, 'skipped' => array_values($existing)];
        });
    }

    /** Change a meter that is not on a connection (in stock, faulty, lost, retired). */
    public function setStatus(Meter $meter, string $status, string $note, User $actor): Meter
    {
        if (! in_array($status, ['AVAILABLE', 'FAULTY', 'LOST', 'RETIRED'], true)) {
            throw ValidationException::withMessages(['status' => 'Choose a status.']);
        }

        return DB::transaction(function () use ($meter, $status, $note, $actor) {
            $actor = Staff::admin($actor);
            $meter = Meter::query()->lockForUpdate()->findOrFail($meter->id);
            if (MeterInstallation::query()->where('meter_id', $meter->id)->whereNull('removed_at')->exists()) {
                throw ValidationException::withMessages(['status' => 'This meter is on a connection. Replace it from the customer\'s page first.']);
            }
            $notes = trim(collect([$meter->notes, filled($note) ? now()->format('j M Y').': '.trim($note) : null])->filter()->implode("\n"));
            $meter->update(['status' => $status, 'notes' => $notes !== '' ? $notes : null]);

            return $meter;
        });
    }
}

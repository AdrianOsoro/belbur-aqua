<?php

namespace App\Services;

use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The meters Belbur owns: adding new ones to stock and changing the status of those not installed. */
class MeterStockService
{
    /**
     * The meter numbers on one line. Spaces inside one number ("2310 3325", "AB 77") are kept together, as the
     * install form reads it; several full numbers with spaces between them ("91000004 91000005", "S-1 S-2", a
     * row pasted from a sheet) are several meters (joined, they made one bogus meter).
     *
     * @return list<string>
     */
    private static function numbersOnLine(string $line): array
    {
        $parts = preg_split('/\s+/u', trim($line)) ?: [];
        $grouped = collect($parts)->every(fn ($p) => ctype_digit($p) && strlen($p) <= 4);
        $separate = count($parts) > 1 && ! $grouped && collect($parts)->every(fn ($p) => mb_strlen($p) >= 3 && preg_match('/\d/', $p) === 1);

        return $separate ? $parts : [trim($line)];
    }

    /** @return array{added: list<string>, skipped: list<string>} */
    public function addToStock(string $numbers, User $actor, ?string $notes = null): array
    {
        $list = collect(preg_split('/[\r\n\t,;]+/', $numbers) ?: [])->flatMap(fn ($line) => self::numbersOnLine((string) $line))
            ->map(fn ($n) => Meter::clean((string) $n))->filter()->unique(fn ($n) => Meter::key($n))->values();
        // A meter number has digits: a note pasted with it ("New meter", "Faulty") became a meter of its own.
        if (($junk = $list->first(fn ($n) => preg_match('/\d/', $n) !== 1)) !== null) {
            throw ValidationException::withMessages(['newMeters' => '"'.$junk.'" is not a meter number. Enter only meter numbers, one per line.']);
        }
        if ($list->isEmpty()) {
            throw ValidationException::withMessages(['newMeters' => 'Enter one or more meter numbers.']);
        }
        if ($list->contains(fn ($n) => mb_strlen($n) > 50)) {
            throw ValidationException::withMessages(['newMeters' => 'A meter number can be at most 50 characters.']);
        }

        // One stock entry at a time: two admins adding the same meters at once hit the unique index (a 500 page).
        return DB::transaction(function () use ($list, $actor, $notes) {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-meter-stock'))");
            $actor = Staff::admin($actor);
            // Already registered, however it was typed then ("023103112" is meter 23103112).
            $known = Meter::query()->whereIn(DB::raw(Meter::KEY_SQL), $list->map(fn ($n) => Meter::key($n))->all())->pluck('meter_number')
                ->mapWithKeys(fn ($n) => [Meter::key((string) $n) => (string) $n]);
            $added = $existing = [];
            foreach ($list as $number) {
                if ($known->has(Meter::key($number))) {
                    $existing[] = $number;

                    continue;
                }
                Meter::query()->create(['meter_number' => $number, 'status' => 'AVAILABLE', 'notes' => filled($notes) ? trim((string) $notes) : null]);
                $added[] = $number;
            }

            return ['added' => $added, 'skipped' => $existing];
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
            $notes = trim(collect([$meter->notes, filled($note) ? BusinessDate::today()->format('j M Y').': '.trim($note) : null])->filter()->implode("\n"));
            $meter->update(['status' => $status, 'notes' => $notes !== '' ? $notes : null]);

            return $meter;
        });
    }
}

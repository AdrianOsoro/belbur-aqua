<?php

namespace App\Services;

use App\Jobs\SendInterruptionNotice;
use App\Models\ServiceInterruption;
use App\Models\User;
use App\Models\Zone;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Announces and ends interruptions to supply. Administrators only. */
class InterruptionService
{
    /** @param  list<string>  $zones  the zones affected; ignored when $wholeNetwork */
    public function announce(string $kind, string $cause, array $zones, CarbonInterface $startsAt, ?CarbonInterface $expectedEnd, bool $notify, User $actor, bool $wholeNetwork = false): ServiceInterruption
    {
        if (! in_array($kind, ['PLANNED', 'UNPLANNED'], true)) {
            throw ValidationException::withMessages(['kind' => 'Choose planned or unplanned.']);
        }
        $cause = Messenger::plain($cause, false);
        if (mb_strlen($cause) < 3 || mb_strlen($cause) > 200) {
            throw ValidationException::withMessages(['cause' => 'Say briefly why (3 to 200 characters), e.g. "pipe repair on the main line".']);
        }
        // One emoji or accented letter makes every text in a network-wide notice cost twice as much.
        if (MessageTemplate::parts($cause.str_repeat('a', 160)) > MessageTemplate::parts(str_repeat('a', mb_strlen($cause) + 160))) {
            throw ValidationException::withMessages(['cause' => 'Use plain letters only (no emoji or special characters): they make each text cost about twice as much.']);
        }
        // The whole network only when asked for: an unknown zone (renamed or mistyped) is an error, never "everyone".
        $known = Zone::names();
        $zones = $wholeNetwork ? [] : array_values(array_unique($zones));
        $unknown = array_values(array_diff($zones, $known));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['zones' => 'Unknown zone: '.implode(', ', $unknown).'. Reload the page; it may have been renamed.']);
        }
        if (! $wholeNetwork && $zones === []) {
            throw ValidationException::withMessages(['zones' => 'Choose the zones affected, or tick the whole network.']);
        }
        if ($expectedEnd !== null && $expectedEnd->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages(['expectedEnd' => 'The expected end must be after the start.']);
        }

        $interruption = DB::transaction(function () use ($kind, $cause, $zones, $startsAt, $expectedEnd, $notify, $actor) {
            $actor = Staff::admin($actor);
            // One open interruption per zone at a time: two admins logging the same burst texted every customer
            // twice (and twice again on restore).
            DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-interruptions'))");
            $open = ServiceInterruption::query()->whereNull('ended_at')->with('creator:id,name')->get()
                // (The same cause on overlapping zones: a second planned job on another day is a different one.)
                ->first(fn (ServiceInterruption $i) => mb_strtolower(trim((string) $i->cause)) === mb_strtolower(trim($cause))
                    && ($zones === [] || (array) $i->zones === [] || array_intersect($zones, (array) $i->zones) !== [])
                    // and at about the same time (started already, or within a day of this one)
                    && (abs($i->starts_at->diffInHours($startsAt)) < 24
                        || ($startsAt->greaterThanOrEqualTo($i->starts_at) && $startsAt->lessThanOrEqualTo($i->expected_end_at !== null && $i->expected_end_at->greaterThan(now()) ? $i->expected_end_at : now()->addHour()))));
            if ($open !== null) {
                throw ValidationException::withMessages(['zones' => $open->zonesLabel().' already has an open interruption ("'.$open->cause.'", logged'
                    .($open->creator ? ' by '.$open->creator->name : '').' at '.$open->created_at?->timezone(BusinessDate::timezone())->format('j M g:ia')
                    .'). It is already logged; end it when supply is back.']);
            }
            $interruption = ServiceInterruption::query()->create([
                'kind' => $kind, 'cause' => $cause, 'zones' => $zones, 'starts_at' => $startsAt, 'expected_end_at' => $expectedEnd,
                'notify' => $notify, 'created_by' => $actor->id,
            ]);
            ActivityLog::record('announced', $interruption, [], ucfirst(strtolower($kind)).' interruption for '.$interruption->zonesLabel().': '.$cause);

            return $interruption;
        });
        if ($notify) {
            SendInterruptionNotice::dispatch($interruption->id, 'notice')->afterCommit();
        }

        return $interruption;
    }

    public function end(ServiceInterruption $interruption, CarbonInterface $endedAt, User $actor, bool $notify = true): ServiceInterruption
    {
        $interruption = DB::transaction(function () use ($interruption, $endedAt, $actor, $notify) {
            $actor = Staff::admin($actor);
            $interruption = ServiceInterruption::query()->lockForUpdate()->findOrFail($interruption->id);
            if ($interruption->ended_at !== null) {
                throw ValidationException::withMessages(['endedAt' => 'This interruption has already ended.']);
            }
            if ($endedAt->lessThan($interruption->starts_at)) {
                throw ValidationException::withMessages(['endedAt' => 'Supply cannot be restored before the interruption started.']);
            }
            // (Kept, so a restore notice whose job was lost can be queued again: sms:recover.)
            $interruption->update(['ended_at' => $endedAt, 'ended_by' => $actor->id, 'notify_restored' => $notify && $interruption->notify]);
            ActivityLog::record('restored', $interruption, [], 'Supply restored to '.$interruption->zonesLabel());

            return $interruption;
        });
        if ($notify && $interruption->notify) {
            SendInterruptionNotice::dispatch($interruption->id, 'restored')->afterCommit();
        }

        return $interruption;
    }

    /** Planned work that will not happen: closed with no hours without water, and those already told are told so. */
    public function callOff(ServiceInterruption $interruption, User $actor): ServiceInterruption
    {
        $interruption = DB::transaction(function () use ($interruption, $actor) {
            $actor = Staff::admin($actor);
            $interruption = ServiceInterruption::query()->lockForUpdate()->findOrFail($interruption->id);
            if ($interruption->ended_at !== null) {
                throw ValidationException::withMessages(['callOff' => 'This interruption has already ended.']);
            }
            if ($interruption->hasStarted()) {
                throw ValidationException::withMessages(['callOff' => 'This interruption has already started. Use Supply restored instead.']);
            }
            // (notify_restored: a lost job is queued again by sms:recover.)
            $interruption->update(['ended_at' => $interruption->starts_at, 'called_off_at' => now(), 'ended_by' => $actor->id, 'notify_restored' => $interruption->notify]);
            ActivityLog::record('called off', $interruption, [], 'Planned interruption for '.$interruption->zonesLabel().' called off');

            return $interruption;
        });
        if ($interruption->notify) {
            SendInterruptionNotice::dispatch($interruption->id, 'called_off')->afterCommit();
        }

        return $interruption;
    }

    /** @return Collection<int, ServiceInterruption> current and upcoming, soonest first */
    public function unresolved(): Collection
    {
        return ServiceInterruption::query()->unresolved()->orderBy('starts_at')->get();
    }
}

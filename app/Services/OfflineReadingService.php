<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\OfflineReading;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\ConnectionSearch;
use App\Queries\MeterReadings;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Photos;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Meter readings taken on a phone with no signal, sent when the signal is back.
 *
 * The phone keeps the round's meter list (round()) and each reading with the time it was taken and an id it
 * made up (a uuid), and sends them later (receive()). A reading is saved exactly as the reading screen saves
 * it (ReadingService::record), but for the day it was taken and that day's round: a reading taken on the 30th
 * and sent on the 1st is still the earlier round's. Sending the same uuid again returns what was decided.
 *
 * Nothing is guessed. A reading that cannot be saved as it stands waits for the office (HELD), saying why:
 * far above usual use without "I have checked the reading", a different reading already saved that day, the
 * meter sent back to be read again, the connection or meter changed meanwhile, or any refusal by the
 * reading rules. The office then saves it (with the confirmations it needs) or discards it.
 */
final class OfflineReadingService
{
    /** A phone clock this far ahead of the server is wrong, not early: its time cannot date a reading. */
    private const CLOCK_SKEW_MINUTES = 10;

    /** A reading older than this was not taken on the round it arrives with, or the phone's date is wrong. */
    private const OLDEST_DAYS = 14;

    /** More meters than one round will ever have (it stopped at 500 without saying so). */
    private const ROUND_LIMIT = 5000;

    public function __construct(
        private readonly ReadingService $readings,
        private readonly ConsumptionCheck $consumption,
        private readonly MeterRereadService $rereads,
        private readonly BillingRun $billingRun,
        private readonly BillingService $billing,
        private readonly MeterReadings $meterReadings,
    ) {}

    /**
     * What the phone keeps for the round: every meter still to read, in walk-list order, with what the
     * high-use check needs (the previous reading, usual use a month, months the bill will cover).
     *
     * @return array{round: string, round_label: string, generated_at: string, meters: list<array<string, mixed>>}
     */
    public function round(User $agent): array
    {
        $agent = Staff::readingRecorder($agent);
        $round = ReadingRound::openMonth();
        $rows = $this->billingRun->firstMissingReadings($round, self::ROUND_LIMIT);
        $installations = MeterInstallation::query()->whereIn('connection_id', $rows->pluck('id'))->whereNull('removed_at')
            ->with('connection')->get()->keyBy('connection_id');
        $rereads = $this->rereads->open()->whereIn('connection_id', $rows->pluck('id'))->pluck('connection_id')->flip();

        // What the high-use check needs, for every meter at once (it was four queries a meter: 1,600 for 400).
        $fitted = $rows->filter(fn ($row) => $installations->get($row->id) instanceof MeterInstallation
            && ($row->connection_status === 'ACTIVE' || Staff::permits($agent, 'manage')));
        $periods = [];
        foreach ($fitted as $row) {
            $installation = $installations->get($row->id);
            // The round's month, but a replacement meter's first reading may be for the month it went on.
            $periods[$installation->id] = $installation->installed_at->startOfMonth()->lessThanOrEqualTo($round)
                ? $round : $this->readings->agentBillingMonth($installation, $round);
        }
        // Meters read for the round's own month (almost all): looked up together.
        $forRound = collect();
        $connectionsForRound = collect();
        foreach ($fitted as $row) {
            $installation = $installations->get($row->id);
            if ($installation instanceof MeterInstallation && $periods[$installation->id]->equalTo($round)) {
                $forRound->push($installation);
                $connectionsForRound->push($installation->connection);
            }
        }
        $previous = $this->consumption->previousReadings($forRound, $round);
        $usual = $this->meterReadings->typicalConsumptions(array_keys($periods));
        $months = $this->billing->monthsCoveredMany($connectionsForRound, $round);

        $meters = [];
        foreach ($fitted as $row) {
            $installation = $installations->get($row->id);
            $period = $periods[$installation->id];
            $sameRound = $period->equalTo($round);
            $meters[] = [
                'connection_id' => (int) $row->id,
                'installation_id' => $installation->id,
                'connection_number' => (string) $row->connection_number,
                'customer_name' => (string) $row->customer_name,
                'customer_number' => (string) $row->customer_number,
                'meter_number' => $row->meter_number === null ? null : (string) $row->meter_number,
                'zone' => $row->zone === null ? null : (string) $row->zone,
                'address' => $row->address === null ? null : (string) $row->address,
                'previous_reading' => $sameRound ? $previous[$installation->id] : $this->consumption->previousReading($installation, $period),
                'usual_use' => $usual[$installation->id],
                'months' => $sameRound ? $months[$installation->connection_id] : $this->billing->monthsCovered($installation->connection, $period),
                // Sent back to be read again: that is a check reading, which needs the office's screen (and signal).
                'reread' => $rereads->has($row->id),
                'missed_reason' => $row->missed_reason === null ? null : (string) $row->missed_reason,
            ];
        }

        return [
            'round' => $round->toDateString(),
            'round_label' => $round->format('F Y'),
            'generated_at' => BusinessDate::now()->toIso8601String(),
            'meters' => $meters,
        ];
    }

    /**
     * Save (or hold) a reading sent from the phone. Idempotent on $uuid: the same uuid with the same reading
     * returns the first answer; the same uuid with a different reading is refused.
     *
     * @param  array{uuid: string, connection_id: int, installation_id: int, reading: string, read_at: string, notes: ?string, confirmed_high_use: bool}  $input
     */
    public function receive(User $agent, array $input, ?UploadedFile $photo): OfflineReading
    {
        $agent = Staff::readingRecorder($agent);
        $value = $this->readingValue($input['reading']);
        $readAt = CarbonImmutable::parse($input['read_at'])->setTimezone(BusinessDate::timezone());

        if (($existing = $this->replay($agent, $input, $value, $readAt)) !== null) {
            return $existing;
        }
        $installation = MeterInstallation::query()->whereKey($input['installation_id'])->where('connection_id', $input['connection_id'])->first();
        if ($installation === null) {
            throw ValidationException::withMessages(['installation_id' => 'That meter is not fitted to that connection.']);
        }

        $photoPath = $photo !== null ? Photos::store($photo, BusinessDate::now()->format('Y/m')) : null;
        try {
            $offline = DB::transaction(function () use ($agent, $input, $value, $readAt, $installation, $photoPath) {
                // Inserted first, so a second copy sent at the same moment waits on the uuid and then finds this one.
                $offline = OfflineReading::query()->create([
                    'uuid' => $input['uuid'], 'user_id' => $agent->id, 'connection_id' => $installation->connection_id,
                    'meter_installation_id' => $installation->id, 'reading_value' => $value,
                    // Instants with their offset (BusinessDate::instant): a Nairobi time written without one was
                    // read back by PostgreSQL as UTC, three hours late.
                    'read_at' => BusinessDate::instant($readAt), 'received_at' => BusinessDate::instant(BusinessDate::now()), 'notes' => $input['notes'] === '' ? null : $input['notes'],
                    'photo_path' => $photoPath, 'confirmed_high_use' => $input['confirmed_high_use'],
                    'status' => OfflineReading::HELD, 'held_reason' => 'Not saved yet.',
                ]);
                $this->decide($offline, $agent, confirmHighUse: $offline->confirmed_high_use, confirmSameDay: false, confirmOld: false);

                return $offline;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($photoPath !== null) {
                Storage::disk('reading-photos')->delete($photoPath);
            }

            // The same reading, sent twice at once: the other copy was saved first.
            return $this->replay($agent, $input, $value, $readAt) ?? throw $e;
        } catch (\Throwable $e) {
            if ($photoPath !== null) {
                Storage::disk('reading-photos')->delete($photoPath);
            }
            throw $e;
        }

        return $offline;
    }

    /**
     * The office saves a held reading, ticking what the agent could not: the reading is far above usual use
     * but right ($confirmHighUse), or it should be saved beside the other reading taken that day ($confirmSameDay).
     * Refused readings stay held with the new reason, and the refusal is thrown to the screen.
     */
    public function save(OfflineReading $offline, User $admin, bool $confirmHighUse, bool $confirmSameDay): OfflineReading
    {
        $admin = Staff::admin($admin);

        return DB::transaction(function () use ($offline, $admin, $confirmHighUse, $confirmSameDay) {
            $offline = OfflineReading::query()->whereKey($offline->id)->lockForUpdate()->firstOrFail();
            if ($offline->status !== OfflineReading::HELD) {
                throw ValidationException::withMessages(['offline' => 'This reading was already '.strtolower($offline->status).'.']);
            }
            // Recorded as the agent who read the meter, while they still can; otherwise as the administrator.
            $agent = User::query()->find($offline->user_id);
            $recorder = Staff::permits($agent, 'record-readings') ? $agent : $admin;
            $this->decide($offline, $recorder, $confirmHighUse, $confirmSameDay, confirmOld: true); // (the office sees its date)
            if ($offline->status === OfflineReading::HELD) {
                throw ValidationException::withMessages(['offline' => (string) $offline->held_reason]);
            }
            $offline->update(['resolved_by' => $admin->id, 'resolved_at' => BusinessDate::instant(BusinessDate::now())]);
            ActivityLog::record('saved', $offline->connection, [], 'Saved the reading '.Decimal::quantity((string) $offline->reading_value).' taken offline on '.$offline->read_at->format('j M Y H:i').' (it had been held: checked by the office).');

            return $offline;
        });
    }

    /**
     * What the office needs to decide a held reading: the reading it is measured from, the water used since, and
     * which of the two ticks apply (the same checks as decide()).
     *
     * @return array{previous: string, used: string, highUse: bool, sameDay: ?string}|null null once the meter is gone
     */
    public function questions(OfflineReading $offline): ?array
    {
        $installation = MeterInstallation::query()->with('connection')->find($offline->meter_installation_id);
        if ($installation === null || $installation->removed_at !== null) {
            return null;
        }
        $readDate = CarbonImmutable::parse($offline->read_at->setTimezone(BusinessDate::timezone())->toDateString());
        $period = $this->readings->agentBillingMonth($installation, ReadingRound::monthFor($readDate));
        $value = (string) $offline->reading_value;
        $previous = $this->consumption->previousReading($installation, $period);
        $sameDay = MeterReading::query()->where('meter_installation_id', $installation->id)
            ->whereDate('reading_date', $readDate->toDateString())->orderByDesc('id')->value('reading_value');

        return [
            'previous' => $previous,
            'used' => Decimal::subtract($value, $previous, 4),
            'highUse' => $this->consumption->billingReading($installation, $value, $period) !== null,
            'sameDay' => $sameDay !== null ? (string) $sameDay : null,
        ];
    }

    public function discard(OfflineReading $offline, User $admin, string $reason): OfflineReading
    {
        $admin = Staff::admin($admin);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the reading is set aside.']);
        }

        return DB::transaction(function () use ($offline, $admin, $reason) {
            $offline = OfflineReading::query()->whereKey($offline->id)->lockForUpdate()->firstOrFail();
            if ($offline->status !== OfflineReading::HELD) {
                throw ValidationException::withMessages(['offline' => 'This reading was already '.strtolower($offline->status).'.']);
            }
            $offline->update([
                'status' => OfflineReading::DISCARDED, 'held_reason' => $offline->held_reason.' Set aside: '.trim($reason),
                'resolved_by' => $admin->id, 'resolved_at' => BusinessDate::instant(BusinessDate::now()),
            ]);
            ActivityLog::record('discarded', $offline->connection, [], 'Set aside the reading '.Decimal::quantity((string) $offline->reading_value).' taken offline on '.$offline->read_at->format('j M Y H:i').': '.trim($reason));

            return $offline;
        });
    }

    /**
     * Save the reading if every rule allows it; otherwise leave it HELD with the reason. Runs inside the
     * caller's transaction (ReadingService's own transaction becomes a savepoint, undone on refusal).
     */
    private function decide(OfflineReading $offline, User $recorder, bool $confirmHighUse, bool $confirmSameDay, bool $confirmOld): void
    {
        $hold = function (string $why) use ($offline): void {
            $offline->update(['status' => OfflineReading::HELD, 'held_reason' => $why]);
        };
        $readAt = $offline->read_at->setTimezone(BusinessDate::timezone());
        if ($readAt->greaterThan(BusinessDate::now()->addMinutes(self::CLOCK_SKEW_MINUTES))) {
            $hold('The phone\'s clock said '.$readAt->format('j M Y H:i').', which has not happened yet: check the date on the phone, then the day the meter was really read.');

            return;
        }
        if (! $confirmOld && $readAt->lessThan(BusinessDate::now()->subDays(self::OLDEST_DAYS))) {
            $hold('The phone says this was read on '.$readAt->format('j M Y').', more than '.self::OLDEST_DAYS.' days ago: check the day it was really read.');

            return;
        }
        $installation = MeterInstallation::query()->with('connection')->findOrFail($offline->meter_installation_id);
        if ($installation->removed_at !== null) {
            $hold('This meter was replaced or retired after the reading was taken: check which meter it was read from.');

            return;
        }
        $connection = app(ConnectionSearch::class)->forReading($offline->connection_id, $recorder);
        if (! $connection instanceof Connection) {
            $status = strtolower((string) Connection::query()->whereKey($offline->connection_id)->value('status'));
            $hold('The connection is '.$status.' now: only the office can decide whether this reading counts.');

            return;
        }
        if ($this->rereads->openFor($offline->connection_id) !== null) {
            $hold('This meter was sent back to be read again: the office compares the reading with the bill.');

            return;
        }

        $readDate = CarbonImmutable::parse($readAt->toDateString());
        $period = $this->readings->agentBillingMonth($installation, ReadingRound::monthFor($readDate));
        $value = (string) $offline->reading_value;

        if (! $confirmHighUse && ($why = $this->consumption->billingReading($installation, $value, $period)) !== null) {
            $hold($why);

            return;
        }
        // A reading already saved that day: the same figure is this one arriving twice (sent online when the
        // answer was lost, then again from the phone); another figure needs someone to look.
        $sameDay = MeterReading::query()->where('meter_installation_id', $installation->id)
            ->whereDate('reading_date', $readDate->toDateString())->orderByDesc('id')->first();
        // (Only a reading for the bill: a check reading of the same figure left this one marked saved with no bill.)
        $already = MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')
            ->whereDate('reading_date', $readDate->toDateString())->where('reading_value', $value)->value('id');
        if ($already !== null) {
            $offline->update(['status' => OfflineReading::SAVED, 'held_reason' => null, 'meter_reading_id' => $already]);

            return;
        }
        if ($sameDay !== null && ! $confirmSameDay) {
            $hold('Another reading ('.Decimal::quantity((string) $sameDay->reading_value).') was already saved for this meter on '.$readDate->format('j M Y').'.');

            return;
        }

        try {
            $this->readings->record(
                $installation,
                $period,
                $readDate,
                $value,
                $recorder,
                notes: $offline->notes,
                readingPurpose: 'BILLING',
                confirmedSameDayReadingId: $confirmSameDay ? $sameDay?->id : null,
                expectedConnectionId: $offline->connection_id,
                photoPath: $offline->photo_path,
            );
        } catch (ValidationException $refused) {
            $hold(implode(' ', array_unique(array_merge(...array_values($refused->errors())))));

            return;
        }
        $saved = MeterReading::query()->where('meter_installation_id', $installation->id)
            ->whereDate('reading_date', $readDate->toDateString())->orderByDesc('id')->value('id');
        $offline->update(['status' => OfflineReading::SAVED, 'held_reason' => null, 'meter_reading_id' => $saved]);
    }

    /** @param array{uuid: string, connection_id: int, installation_id: int, read_at: string} $input */
    private function replay(User $agent, array $input, string $value, CarbonImmutable $readAt): ?OfflineReading
    {
        $existing = OfflineReading::query()->where('uuid', $input['uuid'])->first();
        if ($existing === null) {
            return null;
        }
        $same = $existing->user_id === $agent->id && $existing->connection_id === (int) $input['connection_id']
            && $existing->meter_installation_id === (int) $input['installation_id']
            && Decimal::compare((string) $existing->reading_value, $value, 4) === 0
            && $existing->read_at->equalTo($readAt);
        if (! $same) {
            throw ValidationException::withMessages(['uuid' => 'This phone sent a different reading under the same id. Nothing was saved.']);
        }

        return $existing;
    }

    private function readingValue(string $reading): string
    {
        try {
            return Decimal::nonNegative($reading, 4);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['reading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
        }
    }
}

<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\MeterReading;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\ActivityLog;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A reading that looks wrong goes back to the meter agent to read again (owner, 17 Nov 2026), so the
 * administrator no longer arranges re-reads. The bill's text waits for approval meanwhile; the agent's check
 * reading closes the job with what the dial showed, and the approval inbox shows it beside the bill.
 */
class MeterRereadService
{
    /**
     * Reasons a bill is held that a second look at the dial can settle (an estimate has no reading to check). Not a
     * missing photo alone: the reading looks right, and an agent who takes none was sent back to every meter of the
     * round. Bill texts still says there is no photo.
     */
    public const REASONS = ['high', 'first_high', 'zero', 'low'];

    /** How a check that confirms the billed reading is worded in its job's outcome (Bill texts groups on it). */
    public const CONFIRMS = 'matches the billed reading';

    /** A check this many m³ or less from the billed reading confirms it (the meter moves on between the visits). */
    public const MATCH_TOLERANCE = '2';

    public function __construct(private WorkOrderService $jobs) {}

    /** Ask the agent to read the meter behind a held bill again. Once per bill. */
    public function raise(Bill $bill, string $why, User $actor): ?WorkOrder
    {
        if (! (bool) config('billing.reread_flagged', true)) {
            return null;
        }
        $meter = DB::table('meter_readings as r')->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')->where('r.id', $bill->meter_reading_id)->value('m.meter_number');

        return $this->jobs->raise(self::source($bill->id), [
            'type' => 'METER_CHECK', 'connection_id' => $bill->connection_id,
            'title' => 'Read meter '.$meter.' again',
            'description' => $why.' Billed at '.Decimal::quantity((string) $bill->current_reading).' m³. Read the dial again and record what it shows as a check reading.',
        ], $actor);
    }

    /**
     * Open re-read jobs, for the agent's walk list.
     *
     * @return Builder<WorkOrder>
     */
    public function open(): Builder
    {
        return WorkOrder::query()->open()->where('type', 'METER_CHECK')->where('source', 'like', 'reread:bill:%');
    }

    /**
     * Open re-read jobs in walking order (by zone), for the meter agent's list.
     *
     * @return Collection<int, WorkOrder>
     */
    public function openInWalkOrder(int $limit = 50): Collection
    {
        return $this->open()->with(['customer:id,name', 'connection:id,address'])
            ->leftJoin('zones', 'zones.name', '=', 'work_orders.zone')->select('work_orders.*')
            ->orderByRaw('zones.sort_order NULLS LAST')->orderBy('work_orders.id')->limit($limit)->get();
    }

    /** The open re-read job for a connection, if any. */
    public function openFor(int $connectionId): ?WorkOrder
    {
        $job = $this->open()->where('connection_id', $connectionId)->latest('id')->first();

        return $job instanceof WorkOrder ? $job : null;
    }

    /**
     * A check reading closes the connection's re-read job with what the dial showed against the billed reading.
     * Returns the outcome written, or null when no re-read was waiting.
     */
    public function recordResult(MeterReading $check, User $actor): ?string
    {
        $connectionId = (int) DB::table('meter_installations')->where('id', $check->meter_installation_id)->value('connection_id');
        $job = $this->openFor($connectionId);
        if ($job === null) {
            return null;
        }
        $bill = Bill::query()->find((int) substr((string) $job->source, strlen('reread:bill:')));
        $billed = (string) ($bill->current_reading ?? '0');
        $seen = (string) $check->reading_value;
        $difference = Decimal::subtract($seen, $billed, 4);
        $verdict = match (true) {
            Decimal::compare($difference, '-0.5', 4) < 0 => 'lower than the billed reading, so the bill reading looks too high: correct it before sending',
            Decimal::compare($difference, self::MATCH_TOLERANCE, 4) > 0 => 'well above the billed reading, so the bill reading may be too low: check it before sending',
            default => self::CONFIRMS,
        };
        $outcome = 'Read again on '.$check->reading_date->format('j M Y').': '.Decimal::quantity($seen).' m³ (billed '.Decimal::quantity($billed).' m³), '.$verdict.'.';
        // Only this job: other meter checks on the connection (one added by hand) stay open.
        $job->update(['status' => 'DONE', 'outcome' => $outcome, 'completed_at' => now(), 'completed_by' => $actor->id]);
        ActivityLog::record('completed', $job, [], $job->number().' done: '.$outcome);

        return $outcome;
    }

    /**
     * The bill's text was sent or skipped before the agent got there: the second look is no longer needed, so
     * it leaves the agent's "Read again" list. Takes a message subject ("bill:N").
     */
    public function withdrawForSubject(?string $subject, string $why): void
    {
        if (preg_match('/\Abill:(\d+)\z/', (string) $subject, $match) !== 1) {
            return;
        }
        WorkOrder::query()->open()->where('source', self::source((int) $match[1]))->get()
            ->each(fn (WorkOrder $job) => $job->update(['status' => 'CANCELLED', 'outcome' => $why, 'completed_at' => now()]));
    }

    public static function source(int $billId): string
    {
        return 'reread:bill:'.$billId;
    }
}

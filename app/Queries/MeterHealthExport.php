<?php

namespace App\Queries;

use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Every fitted meter on an active connection with what the app knows about its health, for meter-health
 * (belbur-aqua-rust, crates/meter-health), which scores each meter and lists the ones to replace first.
 *
 * Format 1: {"format": 1, "as_of": "2026-12-03", "installations": [{installation_id, connection_id, meter_id, reference,
 *   zone (or null), first_seen (the meter's earliest installation anywhere), last_paid (the account's latest payment
 *   not reversed, or null), bills: [{period, previous, reading, months, estimated}] oldest first,
 *   missed: [{period, reason}] (the walk list's reasons), jobs: [{number, opened, type, status, automatic}] (meter faults,
 *   meter checks and billing queries on the connection since this meter's installation was recorded; automatic: raised by
 *   the app, not by staff), swap_prompts: [{on, outcome}]}]}.
 * No names or phone numbers: the reference is the connection and meter number; jobs go by number.
 */
final class MeterHealthExport
{
    public const FORMAT = 1;

    /** The jobs meter-health reads: a meter fault, a meter check (re-read), a billing query. */
    private const JOB_TYPES = ['METER_FAULT', 'METER_CHECK', 'BILLING_QUERY'];

    /** @return Generator<int, array<string, mixed>> one installation at a time */
    public function installations(): Generator
    {
        $installations = DB::table('meter_installations as i')
            ->join('connections as c', 'c.id', '=', 'i.connection_id')
            ->join('meters as m', 'm.id', '=', 'i.meter_id')
            ->whereNull('i.removed_at')->where('c.status', 'ACTIVE')
            ->select('i.id', 'i.connection_id', 'i.meter_id', 'i.created_at', 'c.customer_id', 'c.connection_number', 'c.zone', 'm.meter_number');

        // 200 meters at a time: a handful of queries per 200, not per meter.
        $batch = [];
        foreach ($installations->lazyById(200, 'i.id', 'id') as $installation) {
            /** @var \stdClass $installation */
            $batch[] = $installation;
            if (count($batch) === 200) {
                yield from $this->withHistory($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->withHistory($batch);
        }
    }

    /**
     * @param  list<\stdClass>  $installations
     * @return Generator<int, array<string, mixed>>
     */
    private function withHistory(array $installations): Generator
    {
        $ids = array_map(fn (\stdClass $i): int => (int) $i->id, $installations);
        $meterIds = array_map(fn (\stdClass $i): int => (int) $i->meter_id, $installations);
        $connectionIds = array_map(fn (\stdClass $i): int => (int) $i->connection_id, $installations);
        $customerIds = array_values(array_filter(array_map(fn (\stdClass $i): int => (int) $i->customer_id, $installations)));

        $bills = DB::table('bills as b')
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->whereIn('r.meter_installation_id', $ids)
            ->where('b.status', '<>', 'VOID')
            ->orderBy('b.billing_period')->orderBy('b.id')
            ->get(['r.meter_installation_id', 'b.billing_period', 'b.previous_reading', 'b.current_reading', 'b.months_covered', 'r.is_estimated'])
            ->groupBy('meter_installation_id');
        // The meter's age: its first installation anywhere (as the Meters page's "In service since").
        $firstSeen = DB::table('meter_installations')->whereIn('meter_id', $meterIds)->groupBy('meter_id')
            ->selectRaw('meter_id, MIN(installed_at) AS first_seen')->pluck('first_seen', 'meter_id');
        $lastPaid = DB::table('payments')->whereIn('customer_id', $customerIds)->whereNull('reversed_at')->groupBy('customer_id')
            ->selectRaw('customer_id, MAX(paid_at) AS last_paid')->pluck('last_paid', 'customer_id');
        $missed = DB::table('missed_readings')->whereIn('meter_installation_id', $ids)->orderBy('billing_period')
            ->get(['meter_installation_id', 'billing_period', 'reason'])->groupBy('meter_installation_id');
        $jobs = DB::table('work_orders')->whereIn('connection_id', $connectionIds)->whereIn('type', self::JOB_TYPES)->orderBy('id')
            ->get(['id', 'connection_id', 'type', 'status', 'source', 'created_at'])->groupBy('connection_id');
        $prompts = DB::table('reading_swap_prompts')->whereIn('meter_installation_id', $ids)->orderBy('id')
            ->get(['meter_installation_id', 'outcome', 'created_at'])->groupBy('meter_installation_id');

        foreach ($installations as $installation) {
            $since = CarbonImmutable::parse((string) $installation->created_at, 'UTC');
            yield [
                'installation_id' => (int) $installation->id,
                'connection_id' => (int) $installation->connection_id,
                'meter_id' => (int) $installation->meter_id,
                'reference' => $installation->connection_number.' / meter '.$installation->meter_number,
                'zone' => filled($installation->zone) ? (string) $installation->zone : null,
                'first_seen' => substr((string) $firstSeen->get($installation->meter_id), 0, 10),
                'last_paid' => $lastPaid->has($installation->customer_id) ? self::businessDate((string) $lastPaid->get($installation->customer_id)) : null,
                'bills' => $bills->get($installation->id, collect())->map(fn (\stdClass $bill): array => [
                    'period' => substr((string) $bill->billing_period, 0, 10),
                    'previous' => (string) $bill->previous_reading,
                    'reading' => (string) $bill->current_reading,
                    'months' => max(1, (int) $bill->months_covered),
                    'estimated' => (bool) $bill->is_estimated,
                ])->values()->all(),
                'missed' => $missed->get($installation->id, collect())->map(fn (\stdClass $m): array => [
                    'period' => substr((string) $m->billing_period, 0, 10), 'reason' => (string) $m->reason,
                ])->values()->all(),
                // Only jobs raised while this meter has been on the connection: the last meter's faults are not this one's.
                'jobs' => $jobs->get($installation->connection_id, collect())
                    ->filter(fn (\stdClass $job): bool => CarbonImmutable::parse((string) $job->created_at, 'UTC')->greaterThanOrEqualTo($since))
                    ->map(fn (\stdClass $job): array => [
                        'number' => 'JOB-'.str_pad((string) $job->id, 5, '0', STR_PAD_LEFT),
                        'opened' => self::businessDate((string) $job->created_at),
                        'type' => (string) $job->type, 'status' => (string) $job->status,
                        // Raised by the app (a re-read for a held bill text, a walk-list fault report), not by staff.
                        'automatic' => $job->source !== null,
                    ])->values()->all(),
                'swap_prompts' => $prompts->get($installation->id, collect())->map(fn (\stdClass $p): array => [
                    'on' => self::businessDate((string) $p->created_at), 'outcome' => (string) $p->outcome,
                ])->values()->all(),
            ];
        }
    }

    /** A stored instant (UTC) as the business date in Nairobi. */
    private static function businessDate(string $instant): string
    {
        return CarbonImmutable::parse($instant, 'UTC')->setTimezone(BusinessDate::timezone())->toDateString();
    }

    /**
     * @param  resource  $stream
     * @return int meters written
     */
    public function write($stream): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        fwrite($stream, '{"format":'.self::FORMAT.',"as_of":"'.BusinessDate::today()->toDateString().'","installations":[');
        $count = 0;
        foreach ($this->installations() as $installation) {
            fwrite($stream, ($count++ === 0 ? "\n" : ",\n").json_encode($installation, $flags));
        }
        fwrite($stream, "\n]}\n");

        return $count;
    }
}

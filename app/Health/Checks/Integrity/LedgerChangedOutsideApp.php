<?php

namespace App\Health\Checks\Integrity;

use App\Health\Check;
use App\Support\BusinessDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the nightly seals (ledger-seal, LedgerSealService) of the last 30 days found: a bill, payment or adjustment changed without
 * the app's own trail (a correction or reversal), or deleted, since it was sealed; and the fingerprint chain
 * rewritten (earlier nights no longer follow from their records).
 */
final class LedgerChangedOutsideApp extends Check
{
    /**
     * ledger-seal finds a change once, then seals the record as it now is: shown for the latest night only, a
     * tampered payment would drop off the page the next night, before anyone had to see it. Not for good, because an
     * integrity finding cannot be marked as OK.
     */
    private const SHOWN_FOR_DAYS = 30;

    public function key(): string
    {
        return 'ledger_changed_outside_app';
    }

    public function label(): string
    {
        return 'Money records changed outside the app';
    }

    public function description(): string
    {
        return 'A bill, payment or adjustment changed or deleted since it was sealed, without a correction or reversal recorded in the app; or the nightly seal chain was rewritten.';
    }

    public function guidance(): string
    {
        return 'Someone or something changed the database directly. Do not correct it by hand: note the record, compare tonight\'s fingerprint with the texts on staff phones, and contact support.';
    }

    public function audience(): string
    {
        return self::INTEGRITY;
    }

    /** The money records may have been tampered with: never one to leave for later. */
    public function severity(): string
    {
        return self::URGENT;
    }

    public function query(): Builder
    {
        $latest = DB::table('ledger_seal_days')->orderByDesc('sealed_on')->limit(1);
        $recent = DB::table('ledger_seal_days')->where('sealed_on', '>', BusinessDate::today()->subDays(self::SHOWN_FOR_DAYS)->toDateString());
        $findings = DB::query()->fromSub($recent, 'day')
            ->crossJoin(DB::raw('jsonb_array_elements(day.findings) AS finding'))
            ->selectRaw("finding->>'key' AS record, finding->>'kind' AS kind, finding->>'sealed_on' AS since, day.sealed_on AS sealed_on");
        $rewritten = DB::query()->fromSub($latest, 'day')->where('day.chain_ok', false)
            ->selectRaw("'chain' AS record, 'rewritten' AS kind, CAST(day.broken_on AS TEXT) AS since, day.sealed_on AS sealed_on");
        $query = DB::query()->fromSub($findings->unionAll($rewritten), 'f');

        return $this->columns($query, "CONCAT(f.record, ':', f.sealed_on)", 'f.record', 'NULL',
            'Found by the nightly seal (ledger-seal).',
            "CASE f.kind WHEN 'changed' THEN 'Changed outside the app' WHEN 'deleted' THEN 'Deleted' ELSE 'Seal chain rewritten' END",
            "CONCAT(CASE f.kind WHEN 'rewritten' THEN 'Earlier nights no longer match their fingerprints, from ' ELSE 'Sealed on ' END, f.since, '; found on ', f.sealed_on)",
            'NULL', 'NULL');
    }
}

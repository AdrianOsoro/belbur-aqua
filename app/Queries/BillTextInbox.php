<?php

namespace App\Queries;

use App\Models\Bill;
use App\Models\SmsMessage;
use App\Services\ConsumptionCheck;
use App\Services\MeterRereadService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bill texts waiting for an administrator to approve, with what is needed to judge the reading behind
 * each one: the reading, the water used, the meter's usual use, and a warning when it looks wrong
 * (meter agents sometimes misread a dial). Approving sends the text; a wrong reading is corrected first.
 */
final class BillTextInbox
{
    /**
     * Use this many times the meter's average (and at least SPIKE_MIN m³ more) is flagged as unusually high. Tightened
     * from 2 times and 5 m³ (owner, 15 Nov 2026) once normal bill texts stopped waiting for approval: a misread that
     * raised 10 m³ to 18 went out unseen.
     */
    public const SPIKE_FACTOR = 1.5;

    public const SPIKE_MIN = 3;

    /** Under this share of the meter's average (and at least SPIKE_MIN m³ less) is flagged as unusually low. */
    public const DROP_FACTOR = 0.5;

    /** The same rules as warning(), in SQL, on the inbox subquery. */
    private const FLAG_SQL = '(inbox.is_estimated OR inbox.usual IS NULL OR inbox.no_photo'
        .' OR (inbox.usual > 0 AND inbox.consumption >= inbox.usual * '.self::SPIKE_FACTOR.' AND inbox.consumption - inbox.usual >= '.self::SPIKE_MIN.')'
        .' OR (inbox.usual > 0 AND inbox.consumption < inbox.usual * '.self::DROP_FACTOR.' AND inbox.usual - inbox.consumption >= '.self::SPIKE_MIN.')'
        .' OR (inbox.consumption = 0 AND inbox.usual > 0)'
        .' OR (inbox.edited_at IS NOT NULL AND (EXISTS (SELECT 1 FROM payments p WHERE p.customer_id = inbox.customer_id AND (p.created_at > inbox.edited_at OR p.reversed_at > inbox.edited_at))'
        .' OR EXISTS (SELECT 1 FROM account_adjustments a WHERE a.customer_id = inbox.customer_id AND a.created_at > inbox.edited_at)'
        .' OR EXISTS (SELECT 1 FROM bill_revisions br JOIN bills rb ON rb.id = br.bill_id JOIN connections rc ON rc.id = rb.connection_id WHERE rc.customer_id = inbox.customer_id AND br.created_at > inbox.edited_at)'
        // (The same new charges as accountChangedSince: the row warned, but "Check these first" left it out.)
        .' OR EXISTS (SELECT 1 FROM service_fees sf JOIN connections fc ON fc.id = sf.connection_id WHERE fc.customer_id = inbox.customer_id AND sf.created_at > inbox.edited_at)'
        .' OR EXISTS (SELECT 1 FROM reconnection_requests rr WHERE rr.customer_id = inbox.customer_id AND (rr.created_at > inbox.edited_at OR rr.cancelled_at > inbox.edited_at))'
        .' OR EXISTS (SELECT 1 FROM bills nb JOIN connections nc ON nc.id = nb.connection_id WHERE nc.customer_id = inbox.customer_id AND nb.created_at > inbox.edited_at))))';

    /** A meter agent's reading with no photo of the dial (an admin's reading, or an estimate, needs none). */
    private const NO_PHOTO_SQL = "r.photo_path IS NULL AND NOT r.is_estimated AND EXISTS (SELECT 1 FROM users ru WHERE ru.id = r.recorded_by AND ru.role = 'METER_AGENT')";

    /** Every held bill text with its bill, reading and the meter's average over its previous three bills. */
    public function query(string $month = '', string $zone = '', string $search = '', bool $flaggedOnly = false): Builder
    {
        $average = MeterReadings::monthlyUse()->whereColumn('monthly_use.meter_installation_id', 'r.meter_installation_id')
            ->whereColumn('monthly_use.billing_period', '<', 'b.billing_period')
            ->orderByDesc('monthly_use.billing_period')->limit(3)->select('monthly_use.consumption');

        $query = DB::table('sms_messages as m')
            // A held corrected-bill text (bill:12:corrected:5) is reviewed here too.
            ->join('bills as b', fn ($join) => $join->on('b.id', '=', 'm.subject_id')->whereIn('m.subject_type', ['bill', 'bill_correction']))
            ->join('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
            ->join('meters as mt', 'mt.id', '=', 'i.meter_id')
            ->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->leftJoin('zones as z', 'z.name', '=', 'c.zone')
            // bill-review's mark (worth checking first), only while the bill still has the figures it reviewed.
            ->leftJoin('bill_review_findings as brf', fn ($join) => $join->on('brf.bill_id', '=', 'b.id')
                ->on('brf.consumption', '=', 'b.consumption')->on('brf.total_charges', '=', 'b.total_charges'))
            ->where('m.kind', 'bill_issued')->where('m.status', SmsMessage::HELD)
            ->select('m.id', 'm.body', 'm.subject', 'm.phone', 'm.edited_at', 'm.error', 'b.id as bill_id', 'b.bill_number', 'b.billing_period', 'b.previous_reading', 'b.current_reading',
                'b.consumption', 'b.months_covered', 'b.total_charges', 'b.due_date', 'r.id as reading_id', 'r.reading_date', 'r.is_estimated', 'r.photo_path', 'mt.meter_number',
                'c.connection_number', 'c.zone', 'z.sort_order as zone_sort', 'cu.id as customer_id', 'cu.name as customer_name', 'cu.customer_number',
                'brf.rank as review_rank', 'brf.at_stake as review_at_stake', 'brf.reasons as review_reasons')
            // The usual use for as many months as this bill covers: a catch-up bill was flagged as "unusually high".
            ->selectSub(DB::query()->fromSub($average, 'avg_bills')->selectRaw('AVG(consumption) * GREATEST(b.months_covered, 1)'), 'usual')
            // The meter agent's second look, when the reading was sent back to read again.
            ->selectSub(DB::table('work_orders')->whereRaw("work_orders.source = CONCAT('reread:bill:', b.id)")->orderByDesc('work_orders.id')->limit(1)
                ->selectRaw("CASE WHEN work_orders.status = 'DONE' THEN work_orders.outcome WHEN work_orders.status IN ('OPEN', 'IN_PROGRESS') THEN 'Sent back to the meter agent to read again.' END"), 'reread')
            // Where that second look stands: waiting, confirmed (the dial matches the bill) or differs.
            ->selectSub(DB::table('work_orders')->whereRaw("work_orders.source = CONCAT('reread:bill:', b.id)")->orderByDesc('work_orders.id')->limit(1)
                ->selectRaw("CASE WHEN work_orders.status IN ('OPEN', 'IN_PROGRESS') THEN 'waiting' WHEN work_orders.status = 'DONE' AND work_orders.outcome LIKE ? THEN 'confirmed' WHEN work_orders.status = 'DONE' THEN 'differs' END",
                    ['%'.MeterRereadService::CONFIRMS.'%']), 'reread_state')
            ->selectRaw('(SELECT name FROM users WHERE users.id = r.recorded_by) AS read_by')
            ->selectRaw('('.self::NO_PHOTO_SQL.') AS no_photo')
            ->when($month !== '', fn (Builder $q) => $q->whereDate('b.billing_period', $month.'-01'))
            ->when($zone !== '', fn (Builder $q) => $q->where('c.zone', $zone))
            ->when(trim($search) !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';
                $q->where(fn (Builder $q) => $q->where('cu.name', 'ilike', $like)->orWhere('cu.customer_number', 'ilike', $like)
                    ->orWhere('c.connection_number', 'ilike', $like)->orWhere('mt.meter_number', 'ilike', $like));
            })
            ->orderByRaw('z.sort_order NULLS LAST')->orderBy('c.zone')->orderBy('c.connection_number')->orderBy('m.id');

        if (! $flaggedOnly) {
            return $query;
        }

        return DB::query()->fromSub($query, 'inbox')->whereRaw(self::FLAG_SQL);
    }

    /**
     * The groups Bill texts is worked in: a second reading says the bill's reading is wrong (correct it first),
     * ready to send (looks normal, or a second reading confirmed it), waiting for the meter agent to read again,
     * and the rest to check by eye. "Check these first" was every text once only flagged ones were held.
     */
    public const GROUPS = ['fix', 'ready', 'waiting', 'check'];

    /** @return literal-string */
    private static function groupSql(string $group): string
    {
        return match ($group) {
            'fix' => "inbox.reread_state = 'differs'",
            'ready' => "(inbox.reread_state = 'confirmed' OR (inbox.reread_state IS NULL AND NOT ".self::FLAG_SQL.'))',
            'waiting' => "inbox.reread_state = 'waiting'",
            default => '(inbox.reread_state IS NULL AND '.self::FLAG_SQL.')',
        };
    }

    /** @return array<string, int> texts in each of GROUPS */
    public function groupCounts(string $month = '', string $zone = '', string $search = ''): array
    {
        $row = DB::query()->fromSub($this->query($month, $zone, $search), 'inbox')->selectRaw(
            'COUNT(*) FILTER (WHERE '.self::groupSql('fix').') AS fix, COUNT(*) FILTER (WHERE '.self::groupSql('ready').') AS ready, '
            .'COUNT(*) FILTER (WHERE '.self::groupSql('waiting').') AS waiting, COUNT(*) FILTER (WHERE '.self::groupSql('check').') AS "check"')->first();

        return array_map(fn (string $group) => (int) ($row->{$group} ?? 0), array_combine(self::GROUPS, self::GROUPS));
    }

    /**
     * $riskFirst: the texts bill-review marked first, riskiest first, then the rest in street order.
     *
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function paginate(string $month = '', string $zone = '', string $search = '', bool $flaggedOnly = false, int $perPage = 50, string $group = '', bool $riskFirst = false): LengthAwarePaginator
    {
        $query = DB::query()->fromSub($this->query($month, $zone, $search, $flaggedOnly), 'inbox')
            ->when(in_array($group, self::GROUPS, true), fn (Builder $q) => $q->whereRaw(self::groupSql($group)))
            ->when($riskFirst, fn (Builder $q) => $q->orderByRaw('inbox.review_rank NULLS LAST'))
            ->orderByRaw('inbox.zone_sort NULLS LAST')->orderBy('inbox.zone')->orderBy('inbox.connection_number')->orderBy('inbox.id');
        $page = $query->paginate($perPage, pageName: 'inboxPage');
        // The page's bills together: one at a time was about six lookups for each text.
        $bills = Bill::query()->with(['connection.customer', 'meterReading.meterInstallation.meter'])
            ->whereIntegerInRaw('id', $page->getCollection()->whereNull('edited_at')->pluck('bill_id')->all())->get()->keyBy('id');
        $page->getCollection()->each(function (\stdClass $row) use ($bills) {
            $row->warning = $this->warning($row);
            $row->body_now = $this->bodyAsSent($row, $bills->get((int) $row->bill_id));
            $reasons = $row->review_reasons === null ? [] : json_decode((string) $row->review_reasons, true);
            $row->review_reasons = is_array($reasons) ? array_values(array_filter($reasons, 'is_array')) : [];
        });

        return $page;
    }

    /**
     * The text as it would go out now: an unedited text is rebuilt with the account as it stands when sent, so
     * the stored one (from the day the bill was issued) showed arrears the customer had since paid.
     */
    public function bodyAsSent(\stdClass $row, ?Bill $bill = null): string
    {
        if ($row->edited_at !== null) {
            return (string) $row->body;
        }
        try {
            $bill ??= Bill::query()->find((int) $row->bill_id);
            if ($bill === null) {
                return (string) $row->body;
            }
            $notifications = app(CustomerNotifications::class);

            return Messenger::plain(str_contains((string) ($row->subject ?? ''), ':corrected:') ? $notifications->correctedBillBody($bill) : $notifications->billBody($bill));
        } catch (\Throwable $exception) {
            report($exception);

            return (string) $row->body;
        }
    }

    /** Held texts in view that bill-review marked worth checking first. */
    public function markedCount(string $month = '', string $zone = '', string $search = ''): int
    {
        return DB::query()->fromSub($this->query($month, $zone, $search), 'inbox')->whereNotNull('review_rank')->count();
    }

    /** @return list<int> held text ids ready to send: normal, or confirmed by a second reading */
    public function readyIds(string $month = '', string $zone = '', string $search = ''): array
    {
        return array_values(array_map('intval', DB::query()->fromSub($this->query($month, $zone, $search), 'inbox')
            ->whereRaw(self::groupSql('ready'))->pluck('id')->all()));
    }

    /** @return list<int> held text ids that look normal (no warning), for "send all that look right" */
    public function normalIds(string $month = '', string $zone = '', string $search = ''): array
    {
        return array_values(array_map('intval', DB::query()->fromSub($this->query($month, $zone, $search), 'inbox')
            ->whereRaw('NOT '.self::FLAG_SQL)->pluck('id')->all()));
    }

    /** @return list<int> */
    public function ids(string $month = '', string $zone = '', string $search = ''): array
    {
        return array_values(array_map('intval', DB::query()->fromSub($this->query($month, $zone, $search), 'inbox')->pluck('id')->all()));
    }

    /**
     * Whether anything in the text's TOTAL DUE changed after the moment given: a payment, reversal or adjustment, a
     * reading correction, or a new charge (a new-service or reconnection fee, a bill on another connection: an edited
     * text was sent asking for 805.61 when 3,305.61 was owed).
     */
    public static function accountChangedSince(int $customerId, mixed $since): bool
    {
        return DB::table('payments')->where('customer_id', $customerId)
            ->where(fn ($q) => $q->where('created_at', '>', $since)->orWhere('reversed_at', '>', $since))->exists()
            || DB::table('account_adjustments')->where('customer_id', $customerId)->where('created_at', '>', $since)->exists()
            // A reading correction changes the bill itself.
            || DB::table('bill_revisions')->join('bills', 'bills.id', '=', 'bill_revisions.bill_id')->join('connections', 'connections.id', '=', 'bills.connection_id')
                ->where('connections.customer_id', $customerId)->where('bill_revisions.created_at', '>', $since)->exists()
            || DB::table('service_fees')->join('connections', 'connections.id', '=', 'service_fees.connection_id')
                ->where('connections.customer_id', $customerId)->where('service_fees.created_at', '>', $since)->exists()
            // (Or cancelled since: its fee came off, and the edited text asked 1,000 more than was owed.)
            || DB::table('reconnection_requests')->where('customer_id', $customerId)->where(fn ($q) => $q->where('created_at', '>', $since)->orWhere('cancelled_at', '>', $since))->exists()
            || DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
                ->where('connections.customer_id', $customerId)->where('bills.created_at', '>', $since)->exists();
    }

    /**
     * Whether a new bill's text should wait for review, by the same rules the inbox flags with (estimated,
     * unusually high or zero use, a meter's first bill). A normal bill's text goes straight out when only
     * flagged texts are held (sms.bill_review_flagged_only).
     */
    public function needsReview(Bill $bill): bool
    {
        return $this->reviewReason($bill) !== null;
    }

    /**
     * Why a new bill's reading needs checking, as a code: estimated, high, first_high, zero, low, no_photo or first
     * (null when it looks normal). Re-reads and leak alerts act on the code, not on the wording.
     */
    public function reviewReason(Bill $bill): ?string
    {
        return $this->review($bill)['code'];
    }

    /** The wording of reviewReason(), for a job or a note. */
    public function reviewText(Bill $bill): string
    {
        return $this->review($bill)['text'] ?? 'The reading looks worth checking.';
    }

    /**
     * The meter's usual use for a bill of this length (the average of its last three actual bills), or null when it
     * has no history, in the app or the Google Sheet before it: what a leak alert compares with.
     */
    public function usualUse(Bill $bill): ?float
    {
        return $this->review($bill)['usual'];
    }

    /**
     * Whether the meter agent is sent back to read this bill's meter again without anyone asking: use that is unusual
     * by the app's own bills, or high for any meter. Compared with the Google Sheet's bills it is only marked for the
     * office, who may still send the agent back.
     */
    public function rereadAtOnce(Bill $bill): bool
    {
        $review = $this->review($bill);

        return in_array($review['code'], MeterRereadService::REASONS, true)
            && (! $review['from_sheet'] || (float) $bill->consumption > ConsumptionCheck::NEW_METER_CEILING * max(1, (int) $bill->months_covered));
    }

    /** @return array{code: ?string, text: ?string, usual: ?float, from_sheet: bool} */
    private function review(Bill $bill): array
    {
        $reading = DB::table('meter_readings as r')->where('r.id', $bill->meter_reading_id)
            ->selectRaw('r.meter_installation_id, r.is_estimated, ('.self::NO_PHOTO_SQL.') AS no_photo')->first();
        if ($reading === null) {
            return ['code' => 'first', 'text' => null, 'usual' => null, 'from_sheet' => false];
        }
        $compared = DB::query()->fromSub(MeterReadings::monthlyUse()->where('meter_installation_id', $reading->meter_installation_id)
            ->where('billing_period', '<', $bill->billing_period)->orderByDesc('billing_period')->limit(3), 'avg_bills')
            ->selectRaw('AVG(consumption) AS usual, COALESCE(BOOL_OR(from_sheet), false) AS from_sheet')->first();
        $usual = $compared?->usual === null ? null : (float) $compared->usual * max(1, (int) $bill->months_covered);

        $assessed = $this->assess((object) [
            'consumption' => $bill->consumption, 'months_covered' => $bill->months_covered, 'previous_reading' => $bill->previous_reading,
            'usual' => $usual, 'is_estimated' => $reading->is_estimated,
            'no_photo' => $reading->no_photo, 'edited_at' => null, 'customer_id' => null,
        ]);

        return ['code' => $assessed['code'] ?? null, 'text' => $assessed['text'] ?? null, 'usual' => $usual, 'from_sheet' => (bool) $compared?->from_sheet];
    }

    /** Why a reading should be checked before its bill is texted, or null when it looks normal. */
    public function warning(\stdClass $row): ?string
    {
        return $this->assess($row)['text'] ?? null;
    }

    /** @return array{code: string, text: string}|null */
    private function assess(\stdClass $row): ?array
    {
        $used = (float) $row->consumption;
        $usual = $row->usual === null ? null : (float) $row->usual;

        // An edited text keeps its wording, so its amounts are as they were when it was edited.
        $changedSinceEdit = $row->edited_at !== null && self::accountChangedSince((int) $row->customer_id, $row->edited_at);

        return match (true) {
            $changedSinceEdit => ['code' => 'edited', 'text' => 'Edited before the account changed (a payment, a charge or a correction): the amounts in it may be out of date. Edit it again, or check before sending.'],
            (bool) $row->is_estimated => ['code' => 'estimated', 'text' => 'Estimated: the meter was not read.'],
            $usual !== null && $usual > 0 && $used >= $usual * self::SPIKE_FACTOR && $used - $usual >= self::SPIKE_MIN => ['code' => 'high', 'text' => 'Unusually high: '.Decimal::format((string) $used, 1).' m³ against a usual '.Decimal::format((string) $usual, 1).' m³.'],
            // A high first bill, before "no photo": the meter agent sends none, and it hid this warning on every
            // first bill at go-live. (Measured from an out-of-date opening reading, it charges every m³ since.)
            $usual === null && $used > ConsumptionCheck::NEW_METER_CEILING * max(1, (int) ($row->months_covered ?? 1)) => ['code' => 'first_high', 'text' => 'First bill on this meter, and high: '.Decimal::format((string) $used, 1).' m³, more than the '
                .(ConsumptionCheck::NEW_METER_CEILING * max(1, (int) ($row->months_covered ?? 1))).' m³ expected. Check the opening reading it was measured from'.(isset($row->previous_reading) ? ' ('.Decimal::quantity((string) $row->previous_reading).')' : '').'.'],
            $used == 0.0 && $usual !== null && $usual > 0 => ['code' => 'zero', 'text' => 'No water used, though this meter usually uses '.Decimal::format((string) $usual, 1).' m³.'],
            $usual !== null && $usual > 0 && $used < $usual * self::DROP_FACTOR && $usual - $used >= self::SPIKE_MIN => ['code' => 'low', 'text' => 'Unusually low: '.Decimal::format((string) $used, 1).' m³ against a usual '.Decimal::format((string) $usual, 1).' m³.'],
            (bool) ($row->no_photo ?? false) => ['code' => 'no_photo', 'text' => 'No photo of the meter: check the reading looks right before sending.'],
            $usual === null => ['code' => 'first', 'text' => 'First bill on this meter: no earlier use to compare with.'],
            default => null,
        };
    }
}

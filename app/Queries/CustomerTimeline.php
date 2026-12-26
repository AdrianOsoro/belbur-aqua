<?php

namespace App\Queries;

use App\Enums\BillStatus;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Payment;
use App\Models\WorkOrder;
use App\Support\BusinessDate;
use App\Support\ChangeLabels;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything that happened on a customer's account, newest first, in one list: bills, payments,
 * meter readings, adjustments, texts, notes and changes to their details or connections. Each
 * source is read with its own limit and the lists are merged, so the cost stays the same however
 * long the customer's history is. Read-only.
 */
final class CustomerTimeline
{
    /**
     * @return Collection<int, array{key: string, at: CarbonImmutable, kind: string, icon: string, tone: string, title: string, detail: string|null, amount: string|null, by: string|null}>
     */
    public function for(Customer $customer, int $limit = 25): Collection
    {
        $tz = BusinessDate::timezone();
        $connectionIds = array_values(array_map('intval', DB::table('connections')->where('customer_id', $customer->id)->pluck('id')->all()));
        $events = collect();

        if ($connectionIds !== []) {
            DB::table('bills')->whereIn('connection_id', $connectionIds)->latest('created_at')->latest('id')->limit($limit)
                ->get(['id', 'bill_number', 'billing_period', 'consumption', 'total_charges', 'status', 'created_at'])
                ->each(fn ($bill) => $events->push($this->event("bill-{$bill->id}", CarbonImmutable::parse($bill->created_at, 'UTC')->setTimezone($tz),
                    'bill', 'document-text', $bill->status === BillStatus::Void->value ? 'zinc' : 'blue',
                    'Bill for '.CarbonImmutable::parse($bill->billing_period)->format('F Y'),
                    "{$bill->bill_number} · ".Decimal::format((string) $bill->consumption).' m³'.($bill->status === BillStatus::Void->value ? ' · void' : ''),
                    (string) $bill->total_charges)));

            DB::table('meter_readings as r')->join('meter_installations as i', 'i.id', '=', 'r.meter_installation_id')
                ->join('meters as m', 'm.id', '=', 'i.meter_id')->leftJoin('users as u', 'u.id', '=', 'r.recorded_by')
                ->whereIn('i.connection_id', $connectionIds)->latest('r.reading_date')->latest('r.id')->limit($limit)
                ->get(['r.id', 'r.reading_date', 'r.created_at', 'r.reading_value', 'r.is_estimated', 'r.reading_purpose', 'm.meter_number', 'u.name as by'])
                ->each(fn ($reading) => $events->push($this->event("reading-{$reading->id}", $this->dated($reading->reading_date, $reading->created_at),
                    'reading', 'clipboard-document-check', $reading->is_estimated ? 'amber' : 'zinc',
                    $reading->is_estimated ? 'Estimated reading' : ($reading->reading_purpose === 'BILLING' ? 'Meter read' : 'Meter reading ('.strtolower(str_replace('_', ' ', (string) $reading->reading_purpose)).')'),
                    Decimal::format((string) $reading->reading_value).' on meter '.$reading->meter_number.($reading->is_estimated ? ' · not read, average used' : ''),
                    null, $reading->by)));
        }

        DB::table('payments as p')->leftJoin('users as u', 'u.id', '=', 'p.recorded_by')->where('p.customer_id', $customer->id)
            ->latest('p.paid_at')->latest('p.id')->limit($limit)
            ->get(['p.id', 'p.payment_number', 'p.amount', 'p.method', 'p.transaction_reference', 'p.paid_at', 'p.reversed_at', 'u.name as by'])
            ->each(fn ($payment) => $events->push($this->event("payment-{$payment->id}", CarbonImmutable::parse($payment->paid_at, 'UTC')->setTimezone($tz),
                'payment', 'banknotes', $payment->reversed_at ? 'zinc' : 'green', $payment->reversed_at ? 'Payment received (later reversed)' : 'Payment received',
                trim(Payment::methodLabel($payment->method).(self::realReference($payment->transaction_reference, $payment->method) ? " · {$payment->transaction_reference}" : '')." · {$payment->payment_number}"),
                (string) $payment->amount, $payment->by)));

        DB::table('payments as p')->leftJoin('users as u', 'u.id', '=', 'p.reversed_by')->where('p.customer_id', $customer->id)->whereNotNull('p.reversed_at')
            ->latest('p.reversed_at')->latest('p.id')->limit($limit)
            ->get(['p.id', 'p.payment_number', 'p.amount', 'p.reversed_at', 'p.reversal_reason', 'p.transferred_to_payment_id', 'u.name as by'])
            ->each(fn ($payment) => $events->push($this->event("reversal-{$payment->id}", CarbonImmutable::parse($payment->reversed_at, 'UTC')->setTimezone($tz),
                'payment', 'arrow-uturn-left', 'red', $payment->transferred_to_payment_id ? 'Payment moved to another account' : 'Payment reversed',
                $payment->payment_number.' · '.$payment->reversal_reason, (string) $payment->amount, $payment->by)));

        // From before the app (Google Sheet), to look back on: already in the opening balance.
        SheetHistory::billsOf($customer->id)->take($limit)
            ->each(fn ($bill) => $events->push($this->event("sheet-bill-{$bill->id}", $this->dated($bill->billed_on, null),
                'bill', 'document-text', 'zinc', 'Bill for '.CarbonImmutable::parse($bill->billing_period)->format('F Y'),
                Decimal::quantity((string) $bill->consumption).' m³ · '.SheetHistory::LABEL, (string) $bill->total_charges)));
        SheetHistory::paymentsOf($customer->id)->take($limit)
            ->each(fn ($payment) => $events->push($this->event("sheet-payment-{$payment->id}", $this->dated($payment->paid_on, null),
                'payment', 'banknotes', 'zinc', 'Payment received', ($payment->reference !== null ? $payment->reference.' · ' : '').SheetHistory::LABEL, (string) $payment->amount)));
        SheetHistory::connectionFees($customer->id)->each(fn ($fee) => $fee->payments->whereNotNull('paid_on')->each(fn ($payment) => $events->push($this->event("sheet-fee-{$payment->id}", $this->dated($payment->paid_on, null),
            'payment', 'banknotes', 'zinc', str_starts_with((string) $payment->amount, '-') ? 'Connection fee refunded' : 'Connection fee paid', ($payment->method !== null ? $payment->method.' · ' : '').SheetHistory::LABEL, ltrim((string) $payment->amount, '-')))));
        SheetHistory::messagesOf($customer->id)->take($limit)
            ->each(fn ($message) => $events->push($this->event("sheet-message-{$message->id}", CarbonImmutable::parse($message->sent_at, 'UTC')->setTimezone($tz),
                'message', 'chat-bubble-left', 'zinc', 'Text sent · '.$message->kind.' · '.SheetHistory::LABEL, Str::limit((string) $message->body, 140))));
        SheetHistory::eventsOf($customer->id)->take($limit)
            ->each(fn ($event) => $events->push($this->event("sheet-event-{$event->id}", $this->dated($event->happened_on, null), 'change', 'arrow-path-rounded-square', 'zinc',
                ['disconnected' => 'Water disconnected', 'reconnected' => 'Water reconnected', 'meter' => 'Meter replaced'][$event->kind] ?? ucfirst((string) $event->kind),
                ($event->detail !== null ? $event->detail.' · ' : '').SheetHistory::LABEL)));

        DB::table('account_adjustments as a')->leftJoin('users as u', 'u.id', '=', 'a.created_by')->where('a.customer_id', $customer->id)
            ->latest('a.adjustment_date')->latest('a.id')->limit($limit)
            ->get(['a.id', 'a.type', 'a.category', 'a.amount', 'a.reason', 'a.adjustment_date', 'a.created_at', 'u.name as by'])
            ->each(fn ($adjustment) => $events->push($this->event("adjustment-{$adjustment->id}", $this->dated($adjustment->adjustment_date, $adjustment->created_at),
                'adjustment', 'adjustments-horizontal', 'violet', $adjustment->category === 'REFUND' ? 'Credit refunded' : ucfirst(strtolower(str_replace('_', ' ', (string) $adjustment->type))),
                $adjustment->reason, (string) $adjustment->amount, $adjustment->by)));

        DB::table('sms_messages as s')->leftJoin('users as u', 'u.id', '=', 's.sent_by')->where('s.customer_id', $customer->id)
            ->latest('s.created_at')->latest('s.id')->limit($limit)
            ->get(['s.id', 's.kind', 's.status', 's.body', 's.created_at', 'u.name as by'])
            ->each(fn ($message) => $events->push($this->event("sms-{$message->id}", CarbonImmutable::parse($message->created_at, 'UTC')->setTimezone($tz),
                'message', 'chat-bubble-left', $message->status === 'FAILED' ? 'red' : 'sky',
                'Text '.match ($message->status) {
                    'SENT', 'DELIVERED' => 'sent', 'FAILED' => 'failed', 'HELD' => 'waiting for review', 'UNCONFIRMED' => 'not confirmed',
                    'PAUSED' => 'paused', 'LOGGED' => 'logged (not sent)', 'SKIPPED' => 'skipped', default => 'queued'
                }
                .' · '.str_replace('_', ' ', (string) $message->kind),
                Str::limit((string) $message->body, 140), null, $message->by)));

        WorkOrder::query()->with('creator:id,name')->where('customer_id', $customer->id)->latest('id')->limit($limit)->get()
            ->each(fn (WorkOrder $job) => $events->push($this->event("job-{$job->id}", CarbonImmutable::parse($job->created_at)->setTimezone($tz),
                'job', 'wrench', $job->isOpen() ? 'amber' : 'zinc', 'Job: '.$job->title,
                $job->number().' · '.WorkOrder::STATUSES[$job->status].($job->outcome ? ' · '.$job->outcome : ''), null, $job->creator?->name)));

        CustomerNote::query()->with('author:id,name')->where('customer_id', $customer->id)->latest('id')->limit($limit)->get()
            ->each(fn (CustomerNote $note) => $events->push($this->event("note-{$note->id}", CarbonImmutable::parse($note->created_at)->setTimezone($tz),
                'note', 'pencil', 'yellow', $note->pinned ? 'Pinned note' : 'Note', $note->body, null, $note->author?->name)));

        $this->activity($customer->id, $connectionIds, $limit)
            ->each(fn (Activity $entry) => $events->push($this->event("activity-{$entry->id}", CarbonImmutable::parse($entry->created_at)->setTimezone($tz),
                'change', 'arrow-path-rounded-square', 'zinc', self::activityTitle($entry), $entry->subject_label, null, $entry->actor?->name)));

        return $events->sortByDesc(fn (array $event) => $event['at']->getTimestamp())->values()->take($limit);
    }

    /**
     * Water billed per month for the last twelve months, oldest first, months without a bill as zero.
     *
     * @return list<array{month: CarbonImmutable, consumption: float, estimated: bool, billed: bool}>
     */
    public function monthlyUse(Customer $customer, int $months = 12): array
    {
        $start = BusinessDate::today()->startOfMonth()->subMonths($months - 1);
        $rows = DB::table('bills as b')->join('connections as c', 'c.id', '=', 'b.connection_id')
            ->leftJoin('meter_readings as r', 'r.id', '=', 'b.meter_reading_id')
            ->where('c.customer_id', $customer->id)->where('b.status', '<>', BillStatus::Void->value)->where('b.billing_period', '>=', $start->toDateString())
            ->groupByRaw("TO_CHAR(b.billing_period, 'YYYY-MM')")
            ->selectRaw("TO_CHAR(b.billing_period, 'YYYY-MM') AS month, SUM(b.consumption) AS consumption, BOOL_OR(COALESCE(r.is_estimated, false)) AS estimated")
            ->get()->keyBy('month');
        $earlier = SheetHistory::bills()->where('h.customer_id', $customer->id)->where('h.billing_period', '>=', $start->toDateString())
            ->groupByRaw("TO_CHAR(h.billing_period, 'YYYY-MM')")
            ->selectRaw("TO_CHAR(h.billing_period, 'YYYY-MM') AS month, SUM(h.consumption) AS consumption, false AS estimated")
            ->get()->keyBy('month');
        $rows = $earlier->merge($rows);

        return array_values(collect(range(0, $months - 1))->map(function (int $offset) use ($start, $rows) {
            $month = $start->addMonths($offset);
            $row = $rows->get($month->format('Y-m'));

            // billed: whether there is a bill for the month at all (a month before the first bill is not "0 m³ used").
            return ['month' => $month, 'consumption' => (float) ($row->consumption ?? 0), 'estimated' => (bool) ($row->estimated ?? false), 'billed' => $row !== null];
        })->all());
    }

    /**
     * @param  list<int>  $connectionIds
     * @return Collection<int, Activity>
     */
    private function activity(int $customerId, array $connectionIds, int $limit): Collection
    {
        return Activity::query()->with('actor:id,name')
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('subject_type', 'Customer')->where('subject_id', (string) $customerId))
                ->when($connectionIds !== [], fn ($q) => $q->orWhere(fn ($q) => $q->where('subject_type', 'Connection')->whereIn('subject_id', array_map('strval', $connectionIds)))))
            ->latest('id')->limit($limit)->get();
    }

    /** A dated record shown at its date, with the time it was entered when that was the same day. */
    private function dated(mixed $date, mixed $createdAt): CarbonImmutable
    {
        $tz = BusinessDate::timezone();
        $day = CarbonImmutable::parse((string) $date, $tz)->startOfDay();
        $entered = $createdAt ? CarbonImmutable::parse((string) $createdAt, 'UTC')->setTimezone($tz) : null;

        return $entered && $entered->isSameDay($day) ? $entered : $day->setTime(12, 0);
    }

    /**
     * @return array{key: string, at: CarbonImmutable, kind: string, icon: string, tone: string, title: string, detail: string|null, amount: string|null, by: string|null}
     */
    private function event(string $key, CarbonImmutable $at, string $kind, string $icon, string $tone, string $title, ?string $detail = null, ?string $amount = null, ?string $by = null): array
    {
        return ['key' => $key, 'at' => $at, 'kind' => $kind, 'icon' => $icon, 'tone' => $tone, 'title' => $title, 'detail' => $detail, 'amount' => $amount, 'by' => $by];
    }

    /** A reference that only repeats the method ("M-PESA" on an M-Pesa payment) adds nothing: "M-Pesa · M-PESA". */
    private static function realReference(?string $reference, ?string $method): bool
    {
        $plain = fn (?string $text) => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $text));

        return $plain($reference) !== '' && $plain($reference) !== $plain($method) && $plain($reference) !== $plain(Payment::methodLabel($method));
    }

    /** What changed, in words: an edit without a description showed only the record's number. */
    private static function activityTitle(Activity $entry): string
    {
        if (filled($entry->description)) {
            return (string) $entry->description;
        }
        // Words a person uses, not column names: it read "Created: zone, status, customer id, connected at".
        $subject = ucfirst(strtolower(Str::headline($entry->subject_type)));
        $fields = array_values(array_filter(array_map(fn (string $field) => ChangeLabels::for($field), array_keys($entry->changes ?? []))));
        $list = $fields !== [] ? ': '.implode(', ', $fields) : '';

        return match ($entry->action) {
            'created' => $subject.' added',
            'updated' => $subject.' details changed'.$list,
            'deleted' => $subject.' removed',
            default => ucfirst(str_replace('_', ' ', $entry->action)).$list,
        };
    }
}

<?php

namespace App\Queries;

use App\Models\Payment;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use Carbon\CarbonImmutable;

/**
 * The administrator's home page: how this month is going and what needs doing today.
 * Figures are for the current Nairobi calendar month.
 */
final class AdminOverview
{
    /** How many bill months the graph shows. */
    public const BILL_MONTHS = 5;

    public function __construct(private BillingRun $billingRun, private CustomerDirectory $customers, private TodayChecklist $checklist, private DoneToday $done, private WaterBalance $water) {}

    /**
     * @return array{
     *     month: CarbonImmutable,
     *     calendarMonth: CarbonImmutable,
     *     collected: string,
     *     owed: string,
     *     disconnected: int,
     *     toRead: int,
     *     history: list<array{month: CarbonImmutable, billed: string, paid: string, share: float|null, due: bool}>,
     *     checklist: list<array{key: string, tone: string, icon: string, text: string, action: string, url: string, count: int|null, short: string, verb: string, rows: list<array{label: string, detail: string, url: string, dismiss?: string}>}>,
     *     done: list<array{text: string, at: CarbonImmutable}>
     * }
     */
    public function data(): array
    {
        $today = BusinessDate::today();
        // Readings and bills: the month being read (in early November, October). Money: this calendar month.
        $month = ReadingRound::openMonth();
        $calendarMonth = $today->startOfMonth();
        // The agent's round: active connections only, as on the list below (a disconnected meter's final bill
        // is for the billing run, and counted it as "to read" though no one would read it).
        $run = $this->billingRun->summary($month, includeDisconnected: false);

        // Payment instants are stored in UTC; the month boundaries are Nairobi midnights.
        // As the finance report: money received this month less payments reversed this month (a transfer moves
        // money between accounts, so neither side counts). Counting only payments still standing changed a
        // past month's figure whenever an old payment was reversed.
        $from = BusinessDate::instant($calendarMonth);
        $to = BusinessDate::instant($calendarMonth->addMonth());
        $collected = Decimal::subtract(
            Decimal::normalize((string) Payment::query()->whereNull('transferred_from_payment_id')->where('paid_at', '>=', $from)->where('paid_at', '<', $to)->sum('amount')),
            Decimal::normalize((string) Payment::query()->whereNotNull('reversed_at')->whereNull('transferred_to_payment_id')->where('reversed_at', '>=', $from)->where('reversed_at', '<', $to)->sum('amount')),
        );
        // The month the app took over in: what the Google Sheet had already received counts too.
        $collected = Decimal::add($collected, SheetHistory::received($calendarMonth, $calendarMonth->addMonth()));

        // The latest bill months: each month's water bills and how much of them is paid so far. Money received in a month
        // was once set against the bills issued that month, but bills go out on the 26th–28th and are paid in the
        // next month: November read 12% collected and December 106%, and the ring said "nothing billed" for most
        // of every month.
        $history = array_values(array_filter(array_map(fn (array $m): array => [
            'month' => $m['period'], 'billed' => $m['billed'], 'paid' => $m['paid'],
            'share' => self::rate($m['paid'], $m['billed']), 'due' => $m['due'],
        ], $this->water->withEarlier()->billing($calendarMonth->subMonths(self::BILL_MONTHS), $calendarMonth)), fn (array $m): bool => Decimal::compare($m['billed'], '0') > 0));
        // As on the Customers page: active customers, what they owe in all, and those with a disconnected connection.
        $customers = $this->customers->stats();

        return [
            'month' => $month,
            'calendarMonth' => $calendarMonth,
            'collected' => Decimal::normalize((string) $collected),
            'owed' => $customers['total_outstanding'],
            'disconnected' => $customers['disconnected'],
            'toRead' => $run['missing_readings'],
            'history' => array_slice($history, -self::BILL_MONTHS),
            'checklist' => $this->checklist->forOverview($run['missing_readings']),
            'done' => $this->done->latest(),
        ];
    }

    /** Paid as a share of billed, in percent; null when nothing was billed. */
    private static function rate(string $collected, string $billed): ?float
    {
        return Decimal::compare($billed, '0') > 0 ? round((float) bcdiv(bcmul(Decimal::normalize($collected), '100', 4), Decimal::normalize($billed), 4), 1) : null;
    }
}

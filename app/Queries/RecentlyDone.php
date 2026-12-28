<?php

namespace App\Queries;

use App\Models\BackupReport;
use App\Models\SmsMessage;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What was finished lately, by the app or by staff, for the overview's "Done for you": read from the records
 * themselves, so work shows here only once it is really saved. One line for each kind of work and day, latest day
 * first, so a quiet morning still shows yesterday's work. Days are Nairobi days.
 */
final class RecentlyDone
{
    /** How far back it looks. */
    private const DAYS = 7;

    /** @return list<array{text: string, at: CarbonImmutable, when: string}> latest first */
    public function latest(int $limit = 3): array
    {
        $done = [];

        // (A payment moved from one account to another is not new money, and one reversed since does not stand.)
        $payments = fn () => DB::table('payments')->whereNull('reversed_at')->whereNull('transferred_from_payment_id');
        $this->count($done, $payments()->where('method', 'MPESA'), 'created_at', 'M-Pesa payment recorded', 'M-Pesa payments recorded');
        $this->count($done, $payments()->where('method', '<>', 'MPESA'), 'created_at', 'cash or bank payment recorded', 'cash or bank payments recorded');
        $this->count($done, DB::table('meter_readings')->where('is_estimated', false), 'created_at', 'meter read', 'meters read');
        $this->count($done, DB::table('bill_reviews'), 'reviewed_at', 'bill checked', 'bills checked', 'SUM(bills_reviewed)');

        $texts = fn () => DB::table('sms_messages')->whereNotNull('customer_id');
        $sent = [SmsMessage::SENT, SmsMessage::DELIVERED];
        $this->count($done, $texts()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD), 'created_at', 'bill text prepared', 'bill texts prepared');
        $this->count($done, $texts()->where('kind', 'bill_issued')->whereIn('status', $sent), 'sent_at', 'bill text sent', 'bill texts sent');
        $this->count($done, $texts()->where('kind', '<>', 'bill_issued')->whereIn('status', $sent), 'sent_at', 'customer message sent', 'customer messages sent');

        $this->count($done, DB::table('work_orders')->where('status', 'DONE'), 'completed_at', 'job finished', 'jobs finished');
        $this->count($done, DB::table('connection_status_events')->where('event_type', 'DISCONNECTION'), 'created_at', 'connection disconnected', 'connections disconnected');
        $this->count($done, DB::table('connection_status_events')->where('event_type', 'RECONNECTION'), 'created_at', 'connection reconnected', 'connections reconnected');
        $this->count($done, DB::table('billing_periods')->where('status', 'CLOSED'), 'closed_at', 'month closed', 'months closed');

        $backup = BackupReport::latestOf(BackupReport::BACKUP, okOnly: true);
        if ($backup !== null && $backup->finished_at->gte(BusinessDate::today()->subDays(self::DAYS - 1))) {
            $done[] = ['text' => 'Records backed up', 'at' => CarbonImmutable::instance($backup->finished_at)];
        }

        usort($done, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_map(fn (array $item): array => $item + ['when' => self::when($item['at'])], array_slice($done, 0, $limit));
    }

    /**
     * Add one line for each day with this kind of work.
     *
     * @param  list<array{text: string, at: CarbonImmutable}>  $done
     * @param  literal-string  $column  when it was done, stored in UTC
     * @param  literal-string  $count
     */
    private function count(array &$done, Builder $rows, string $column, string $one, string $many, string $count = 'COUNT(*)'): void
    {
        $days = $rows->where($column, '>=', self::since())
            ->selectRaw("({$column} AT TIME ZONE 'UTC' AT TIME ZONE ?)::date AS day, {$count} AS n, MAX({$column}) AS at", [BusinessDate::timezone()])
            ->groupByRaw('1')->get();
        foreach ($days as $day) {
            if ((int) $day->n > 0) {
                $done[] = ['text' => number_format((int) $day->n).' '.((int) $day->n === 1 ? $one : $many), 'at' => CarbonImmutable::parse((string) $day->at, 'UTC')];
            }
        }
    }

    private static function since(): string
    {
        return BusinessDate::instant(BusinessDate::today()->subDays(self::DAYS - 1));
    }

    private static function when(CarbonImmutable $at): string
    {
        $day = $at->timezone(BusinessDate::timezone())->format('Y-m-d');

        return match ($day) {
            BusinessDate::today()->format('Y-m-d') => 'Today',
            BusinessDate::today()->subDay()->format('Y-m-d') => 'Yesterday',
            default => CarbonImmutable::parse($day)->format('l'),
        };
    }
}

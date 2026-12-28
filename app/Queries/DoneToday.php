<?php

namespace App\Queries;

use App\Models\BackupReport;
use App\Models\SmsMessage;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What has been finished today, by the app or by staff, for the overview's "Done for you": read from the records
 * themselves, so a task shows here only once its work is really saved. The day is the Nairobi day.
 */
final class DoneToday
{
    /** @return list<array{text: string, at: CarbonImmutable}> latest first */
    public function latest(int $limit = 4): array
    {
        $since = BusinessDate::instant(BusinessDate::today());
        $done = [];
        $add = function (Builder $rows, string $column, string $one, string $many, string $count = 'COUNT(*)') use (&$done, $since): void {
            $row = $rows->where($column, '>=', $since)->selectRaw("{$count} AS n, MAX({$column}) AS at")->first();
            $n = (int) ($row->n ?? 0);
            if ($n > 0) {
                $done[] = ['text' => number_format($n).' '.($n === 1 ? $one : $many), 'at' => CarbonImmutable::parse((string) $row->at, 'UTC')];
            }
        };

        // (A payment moved from one account to another is not new money, and one reversed since does not stand.)
        $payments = fn () => DB::table('payments')->whereNull('reversed_at')->whereNull('transferred_from_payment_id');
        $add($payments()->where('method', 'MPESA'), 'created_at', 'M-Pesa payment recorded', 'M-Pesa payments recorded');
        $add($payments()->where('method', '<>', 'MPESA'), 'created_at', 'cash or bank payment recorded', 'cash or bank payments recorded');
        $add(DB::table('meter_readings')->where('is_estimated', false), 'created_at', 'meter read', 'meters read');
        $add(DB::table('bill_reviews'), 'reviewed_at', 'bill checked', 'bills checked', 'SUM(bills_reviewed)');

        $texts = fn () => DB::table('sms_messages')->whereNotNull('customer_id');
        $sent = [SmsMessage::SENT, SmsMessage::DELIVERED];
        $add($texts()->where('kind', 'bill_issued')->where('status', SmsMessage::HELD), 'created_at', 'bill text prepared', 'bill texts prepared');
        $add($texts()->where('kind', 'bill_issued')->whereIn('status', $sent), 'sent_at', 'bill text sent', 'bill texts sent');
        $add($texts()->where('kind', '<>', 'bill_issued')->whereIn('status', $sent), 'sent_at', 'customer message sent', 'customer messages sent');

        $add(DB::table('work_orders')->where('status', 'DONE'), 'completed_at', 'job finished', 'jobs finished');
        $add(DB::table('connection_status_events')->where('event_type', 'DISCONNECTION'), 'created_at', 'connection disconnected', 'connections disconnected');
        $add(DB::table('connection_status_events')->where('event_type', 'RECONNECTION'), 'created_at', 'connection reconnected', 'connections reconnected');
        $add(DB::table('billing_periods')->where('status', 'CLOSED'), 'closed_at', 'month closed', 'months closed');

        $backup = BackupReport::latestOf(BackupReport::BACKUP, okOnly: true);
        if ($backup !== null && $backup->finished_at->gte(BusinessDate::today())) {
            $done[] = ['text' => 'Records backed up', 'at' => CarbonImmutable::instance($backup->finished_at)];
        }

        usort($done, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_slice($done, 0, $limit);
    }
}

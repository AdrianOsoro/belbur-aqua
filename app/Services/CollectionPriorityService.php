<?php

namespace App\Services;

use App\Queries\CollectionsWorklist;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Who to call first among the customers due for disconnection, worked out from their payment history by
 * collection-priority (belbur-aqua-rust), with the reasons, kept in collection_priorities for the
 * disconnections page. Only payment behaviour is sent (no names or phones). Optional: without the binary
 * (config billing.collection_priority_binary) it does nothing.
 */
final class CollectionPriorityService
{
    public function __construct(private readonly CollectionsWorklist $worklist) {}

    public function binary(): string
    {
        return (string) config('billing.collection_priority_binary');
    }

    public function installed(): bool
    {
        return is_file($this->binary()) && is_executable($this->binary());
    }

    /** @return array{format: int, today: string, customers: list<array<string, mixed>>} */
    public function export(): array
    {
        $zone = BusinessDate::timezone();
        $today = BusinessDate::today();
        $since = $today->subMonths(12)->toDateString();
        $ids = array_map('intval', DB::query()->fromSub($this->worklist->dueForDisconnection(), 'due')->pluck('id')->all());
        $day = fn (mixed $value): string => CarbonImmutable::parse((string) $value, 'UTC')->setTimezone($zone)->toDateString();

        $customers = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $bills = $payments = $broken = [];
            $rows = DB::table('bills')->join('connections', 'connections.id', '=', 'bills.connection_id')
                ->whereIn('connections.customer_id', $chunk)->where('bills.status', '<>', 'VOID')->where('bills.due_date', '>=', $since)
                ->orderBy('bills.due_date')->orderBy('bills.id')
                ->select('connections.customer_id', 'bills.due_date', 'bills.total_charges', 'bills.status')
                // Paid in full on the day of the last live payment allocated to it.
                ->selectSub(DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
                    ->whereColumn('a.bill_id', 'bills.id')->whereNull('p.reversed_at')->selectRaw('MAX(p.paid_at)'), 'last_paid_at')
                ->get();
            foreach ($rows as $bill) {
                $bills[(int) $bill->customer_id][] = [
                    'due_date' => substr((string) $bill->due_date, 0, 10),
                    'amount' => (string) $bill->total_charges,
                    'paid_on' => $bill->status === 'PAID' && $bill->last_paid_at !== null ? $day($bill->last_paid_at) : null,
                ];
            }
            $rows = DB::table('payments')->whereIn('customer_id', $chunk)->whereNull('reversed_at')
                ->where('paid_at', '>=', BusinessDate::instant(CarbonImmutable::parse($since, $zone)))
                ->orderBy('paid_at')->get(['customer_id', 'paid_at']);
            foreach ($rows as $payment) {
                $payments[(int) $payment->customer_id][] = $day($payment->paid_at);
            }
            $rows = DB::table('payment_arrangements')->whereIn('customer_id', $chunk)->where('status', 'BROKEN')->whereNotNull('ended_at')
                ->get(['customer_id', 'ended_at']);
            foreach ($rows as $plan) {
                $broken[(int) $plan->customer_id][] = $day($plan->ended_at);
            }
            foreach ($chunk as $id) {
                $customers[] = ['customer_id' => $id, 'bills' => $bills[$id] ?? [], 'payments' => $payments[$id] ?? [], 'broken_plans' => $broken[$id] ?? []];
            }
        }

        return ['format' => 1, 'today' => $today->toDateString(), 'customers' => $customers];
    }

    /** @return int|null customers scored, or null when collection-priority is not installed */
    public function run(): ?int
    {
        if (! $this->installed()) {
            return null;
        }
        $result = Process::timeout(300)->input(json_encode($this->export(), JSON_THROW_ON_ERROR))->run([$this->binary(), '--json', '-']);
        $report = json_decode($result->output(), true);
        if (! $result->successful() || ! is_array($report) || ! is_array($report['priorities'] ?? null)) {
            throw new RuntimeException('collection-priority failed (exit '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), 0, 500));
        }

        return $this->keep(array_values($report['priorities']));
    }

    /** @param list<mixed> $priorities */
    public function keep(array $priorities): int
    {
        return DB::transaction(function () use ($priorities) {
            DB::table('collection_priorities')->delete();
            $now = BusinessDate::instant(BusinessDate::now());
            foreach ($priorities as $p) {
                if (! is_array($p) || ! is_int($p['customer_id'] ?? null) || ! is_int($p['score'] ?? null) || ! is_array($p['reasons'] ?? null)) {
                    throw new RuntimeException('collection-priority gave a priority this app cannot read.');
                }
                DB::table('collection_priorities')->insertOrIgnore([
                    'customer_id' => $p['customer_id'], 'score' => $p['score'],
                    'reasons' => json_encode(array_values(array_filter($p['reasons'], 'is_string')), JSON_THROW_ON_ERROR), 'computed_at' => $now,
                ]);
            }

            return count($priorities);
        });
    }
}

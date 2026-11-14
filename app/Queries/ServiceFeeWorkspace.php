<?php

namespace App\Queries;

use App\Models\Connection;
use App\Models\ServiceFee;
use App\Services\AccountSettlementService;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Read side of the New service fees screen: the worklist of fees still owed and one connection's fee. */
final class ServiceFeeWorkspace
{
    /**
     * Connections of active customers whose new-service fee is not yet assessed or not fully paid,
     * with fee_attention_status, fee_required, fee_paid and fee_balance set on each.
     *
     * @return LengthAwarePaginator<int, Connection>
     */
    public function attention(int $perPage = 25, string $pageName = 'attentionPage', string $view = 'all'): LengthAwarePaginator
    {
        return $this->attentionQuery($view)
            ->with(['customer', 'serviceFee' => fn ($query) => $query->withSum('allocations', 'amount')])
            ->orderBy('connection_number')
            ->paginate($perPage, ['*'], $pageName)
            ->through(function (Connection $connection) {
                $fee = $connection->serviceFee;
                if (! $fee) {
                    return $connection->forceFill(['fee_attention_status' => 'UNALLOCATED', 'fee_required' => null, 'fee_paid' => null, 'fee_balance' => null]);
                }

                ['required' => $required, 'paid' => $paid, 'balance' => $balance] = $this->totals($fee);

                return $connection->forceFill([
                    'fee_attention_status' => Decimal::compare($paid, '0.00', 2) > 0 ? 'PARTIALLY PAID' : 'UNPAID',
                    'fee_required' => $required,
                    'fee_paid' => $paid,
                    'fee_balance' => $balance,
                ]);
            });
    }

    /**
     * How many connections each attention view holds: fees still owed, and connections with no fee set.
     *
     * @return array{owed: int, unset: int}
     */
    public function attentionCounts(): array
    {
        return ['owed' => $this->attentionQuery('owed')->count(), 'unset' => $this->attentionQuery('unset')->count()];
    }

    /** @return Builder<Connection> */
    private function attentionQuery(string $view): Builder
    {
        $owed = fn ($query) => $query->whereHas('serviceFee', fn ($query) => $query->whereRaw(
            'standard_fee + piping_fee > COALESCE((SELECT SUM(amount) FROM payment_allocations WHERE payment_allocations.service_fee_id = service_fees.id), 0)'
        )->whereRaw("NOT EXISTS (SELECT 1 FROM account_adjustments w WHERE w.reference = CONCAT('".AccountSettlementService::WAIVE_PREFIX."', service_fees.id))"));

        return Connection::query()
            ->where(fn ($query) => match ($view) {
                'owed' => $owed($query),
                // (Not a closed connection: no fee can be charged there, and it was listed as still to set.)
                'unset' => $query->whereDoesntHave('serviceFee')->where('status', '!=', 'CLOSED'),
                default => $query->where(fn ($query) => $query->whereDoesntHave('serviceFee')->where('status', '!=', 'CLOSED'))->orWhere(fn ($query) => $owed($query)),
            })
            ->whereHas('customer', fn ($query) => $query->where('status', 'ACTIVE'));
    }

    /**
     * One connection with its fee totals, status and receipts.
     *
     * @return array{selectedConnection: Connection|null, serviceFee: ServiceFee|null, required: string, paid: string, balance: string, status: string|null, payments: mixed}
     */
    public function forConnection(int $connectionId, int $perPage = 25, string $pageName = 'paymentsPage'): array
    {
        $connection = Connection::query()
            ->with(['customer', 'serviceFee' => fn ($query) => $query->withSum('allocations', 'amount')])
            ->find($connectionId);
        $fee = $connection?->serviceFee;
        if ($fee === null) {
            return ['selectedConnection' => $connection, 'serviceFee' => null, 'required' => '0.00', 'paid' => '0.00', 'balance' => '0.00', 'status' => null, 'payments' => collect()];
        }

        ['required' => $required, 'paid' => $paid, 'balance' => $balance] = $this->totals($fee);

        return [
            'selectedConnection' => $connection,
            'serviceFee' => $fee,
            'required' => $required,
            'paid' => $paid,
            'balance' => $fee->isWaived() ? '0.00' : $balance,
            'status' => $fee->isWaived() ? 'WAIVED' : (Decimal::compare($paid, '0.00', 2) === 0
                ? 'UNPAID'
                : (Decimal::compare($paid, $required, 2) >= 0 ? 'PAID' : 'PARTIALLY_PAID')),
            'payments' => $fee->payments()->orderByDesc('payments.paid_at')->orderByDesc('payments.id')->paginate($perPage, ['*'], $pageName),
        ];
    }

    /** @return array{required: string, paid: string, balance: string} */
    private function totals(ServiceFee $fee): array
    {
        $required = Decimal::add($fee->standard_fee, $fee->piping_fee, 2);
        $paid = Decimal::normalize((string) ($fee->allocations_sum_amount ?? '0'));

        return ['required' => $required, 'paid' => $paid, 'balance' => Decimal::subtract($required, $paid, 2)];
    }
}

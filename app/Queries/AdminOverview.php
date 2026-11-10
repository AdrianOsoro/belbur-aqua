<?php

namespace App\Queries;

use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** Figures for the administrator overview dashboard. */
final class AdminOverview
{
    /**
     * @return array{totalCustomers: int, activeConnections: int, disconnectedConnections: int, monthPayments: string, recentConnections: Collection<int, Connection>, dailyCounts: Collection<int, array{label: string, count: int}>, axisStep: int, axisMax: int}
     */
    public function data(): array
    {
        // Headline counts are cheap but run on every dashboard load; a minute of staleness is fine.
        $totals = Cache::remember('belbur.overview', 60, fn (): array => [
            'totalCustomers' => Customer::count(),
            'activeConnections' => Connection::where('status', 'ACTIVE')->count(),
            'disconnectedConnections' => Connection::where('status', 'DISCONNECTED')->count(),
            'monthPayments' => Decimal::normalize((string) Payment::whereBetween('paid_at', [now()->startOfMonth(), now()->endOfMonth()])->sum('amount')),
        ]);

        $dailyCounts = $this->readingsPerDay(7);
        $axisStep = max(1, (int) ceil($dailyCounts->max('count') / 4));

        return $totals + [
            'recentConnections' => Connection::with('customer')->latest()->limit(8)->get(),
            'dailyCounts' => $dailyCounts,
            'axisStep' => $axisStep,
            'axisMax' => $axisStep * 4,
        ];
    }

    /**
     * Meter readings entered per day, oldest first, in one grouped query.
     *
     * @return Collection<int, array{label: string, count: int}>
     */
    private function readingsPerDay(int $days): Collection
    {
        // created_at is stored as UTC wall time and the application timezone is UTC.
        $counts = MeterReading::query()
            ->where('created_at', '>=', now()->subDays($days - 1)->startOfDay())
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range($days - 1, 0))->map(fn (int $offset): array => [
            'label' => now()->subDays($offset)->format('D'),
            'count' => (int) ($counts[now()->subDays($offset)->toDateString()] ?? 0),
        ]);
    }
}

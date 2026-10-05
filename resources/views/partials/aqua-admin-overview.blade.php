@php
    $totalCustomers = \App\Models\Customer::count();
    $activeConnections = \App\Models\Connection::where('status', 'ACTIVE')->count();
    $pendingConnections = \App\Models\Connection::where('status', 'PENDING')->count();
    $monthPayments = \App\Models\Payment::whereBetween('paid_at', [now()->startOfMonth(), now()->endOfMonth()])->sum('amount');
    $recentConnections = \App\Models\Connection::with('customer')->latest()->limit(8)->get();
    $dailyCounts = collect(range(6, 0))->map(function ($offset) {
        $date = now()->subDays($offset);
        return ['label' => $date->format('D'), 'count' => \App\Models\MeterReading::whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->count()];
    });
    $maxCount = max(1, $dailyCounts->max('count'));
@endphp
<div class="ba-titlebar"><div><h1>Business overview</h1><p class="ba-subtitle">Welcome back, {{ auth()->user()->name }}. Here’s how your business is looking.</p></div><a class="ba-primary" href="{{ route('admin.customers.index') }}" wire:navigate>＋ &nbsp; Manage customers</a></div>
<div class="ba-stats">
    <div class="ba-stat"><div class="ba-stat-label">Total customers <flux:icon.users class="size-4" /></div><strong>{{ number_format($totalCustomers) }}</strong><small>Customers in your workspace</small></div>
    <div class="ba-stat"><div class="ba-stat-label">Active connections <flux:icon.check-circle class="size-4" /></div><strong>{{ number_format($activeConnections) }}</strong><small>Connected water accounts</small></div>
    <div class="ba-stat"><div class="ba-stat-label">Payments this month <flux:icon.banknotes class="size-4" /></div><strong style="font-size:24px">KES {{ number_format((float) $monthPayments, 2) }}</strong><small>Recorded in {{ now()->format('F Y') }}</small></div>
    <div class="ba-stat"><div class="ba-stat-label">Pending connections <flux:icon.clock class="size-4" /></div><strong>{{ number_format($pendingConnections) }}</strong><small>Awaiting service activation</small></div>
</div>
<div class="ba-middle">
    <section class="ba-card"><div class="ba-cardtop"><div><h2>A steady flow of business</h2><p class="ba-subtitle">Meter readings recorded over the last seven days</p></div><span class="ba-pill">Last 7 days</span></div><div class="ba-bars" role="img" aria-label="Daily meter readings: {{ $dailyCounts->map(fn ($day) => $day['label'].': '.$day['count'])->implode(', ') }}">@foreach ($dailyCounts as $day)<div class="ba-bar" style="height:{{ $day['count'] / $maxCount * 92 }}%" title="{{ $day['label'] }}: {{ $day['count'] }} readings"></div>@endforeach</div><div class="ba-barlabels">@foreach ($dailyCounts as $day)<span>{{ $day['label'] }} · {{ $day['count'] }}</span>@endforeach</div></section>
    <section class="ba-card"><div class="ba-cardtop"><div><h2>Service management</h2><p class="ba-subtitle">Keep your water accounts moving</p></div><flux:icon.wrench-screwdriver class="size-5" /></div><div class="ba-highlight"><span class="ba-badge pending">{{ $pendingConnections }} pending</span><strong>Ready for the next connection</strong><p>Review service fees and payments before activating customer connections.</p></div><div style="padding:0 24px 23px;display:flex;justify-content:space-between;gap:12px"><a class="ba-link" href="{{ route('admin.service-fees.index') }}" wire:navigate>Manage service fees →</a><a class="ba-link" href="{{ route('admin.reconnections.index') }}" wire:navigate>Reconnections →</a></div></section>
</div>
<section class="ba-card"><div class="ba-cardtop"><div><h2>Recent connections</h2><p class="ba-subtitle">The latest customer water connections</p></div><a class="ba-link" href="{{ route('admin.customers.index') }}" wire:navigate>View customers →</a></div><div class="ba-tablewrap"><table class="ba-table"><thead><tr><th>Customer / connection</th><th>Zone</th><th>Created</th><th>Status</th><th>Action</th></tr></thead><tbody>@forelse ($recentConnections as $connection)<tr><td><strong>{{ $connection->customer?->name ?? 'Unavailable customer' }}</strong><small>{{ $connection->connection_number }}</small></td><td>{{ $connection->zone ?? '—' }}</td><td>{{ $connection->created_at?->format('j M Y') ?? '—' }}</td><td><span class="ba-badge {{ $connection->status === 'PENDING' ? 'pending' : ($connection->status === 'ACTIVE' ? '' : 'inactive') }}">{{ ucfirst(strtolower($connection->status)) }}</span></td><td><a class="ba-link" href="{{ route('admin.customers.index') }}" wire:navigate>Manage →</a></td></tr>@empty<tr><td colspan="5" style="text-align:center;padding:35px;color:var(--ba-muted)">No connections yet. Add a customer to get started.</td></tr>@endforelse</tbody></table></div></section>
<footer class="ba-footer">Belbur Aqua · Live database records · All amounts in KES</footer>

@php
    use Illuminate\Support\Facades\Cache;

    $cacheKey = 'belbur.overview';

    $aggregates = Cache::remember($cacheKey, 60, function () {
        return [
            'totalCustomers' => \App\Models\Customer::count(),
            'activeConnections' => \App\Models\Connection::where('status', 'ACTIVE')->count(),
            'disconnectedConnections' => \App\Models\Connection::where('status', 'DISCONNECTED')->count(),
            // Exact NUMERIC sum kept as a decimal string; never summed through floats.
            'monthPayments' => \App\Support\Decimal::normalize((string) \App\Models\Payment::whereBetween('paid_at', [now()->startOfMonth(), now()->endOfMonth()])->sum('amount')),
        ];
    });

    $totalCustomers = $aggregates['totalCustomers'];
    $activeConnections = $aggregates['activeConnections'];
    $disconnectedConnections = $aggregates['disconnectedConnections'];
    $monthPayments = $aggregates['monthPayments'];

    $recentConnections = \App\Models\Connection::with('customer')
        ->latest()
        ->limit(8)
        ->get();

    // One grouped query for the last seven days (app timezone is UTC, matching stored timestamps).
    $readingsByDay = \App\Models\MeterReading::query()
        ->where('created_at', '>=', now()->subDays(6)->startOfDay())
        ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')
        ->groupBy('day')
        ->pluck('total', 'day');

    $dailyCounts = collect(range(6, 0))->map(fn ($offset) => [
        'label' => now()->subDays($offset)->format('D'),
        'count' => (int) ($readingsByDay[now()->subDays($offset)->toDateString()] ?? 0),
    ]);

    $axisStep = max(
        1,
        (int) ceil($dailyCounts->max('count') / 4)
    );

    $axisMax = $axisStep * 4;
@endphp


<div class="ba-overview">

    {{-- =========================================================
        PAGE TITLE
    ========================================================== --}}

    <div class="ba-titlebar">

        <div>
            <h1>
                Business overview
            </h1>

            <p class="ba-subtitle">
                Welcome back, {{ auth()->user()->name }}.
                Your water operations at a glance.
            </p>
        </div>


        <div class="flex flex-wrap items-center gap-3">
            <a
                class="ba-primary"
                href="{{ route('admin.customers.index') }}"
                wire:navigate
            >
                ＋ &nbsp; Manage customers
            </a>

            <a
                class="ba-link"
                href="{{ route('admin.customers.import') }}"
                wire:navigate
            >
                Import customers →
            </a>
        </div>

    </div>


    {{-- =========================================================
        DASHBOARD STATISTICS
    ========================================================== --}}

    <div class="ba-stats">

        {{-- Total customers --}}
        <div class="ba-stat">

            <div class="ba-stat-label">
                Total customers

                <flux:icon.users
                    class="size-4"
                />
            </div>

            <strong>
                {{ number_format($totalCustomers) }}
            </strong>

            <small>
                Customers in your workspace
            </small>

        </div>


        {{-- Active connections --}}
        <div class="ba-stat">

            <div class="ba-stat-label">
                Active connections

                <flux:icon.check-circle
                    class="size-4"
                />
            </div>

            <strong>
                {{ number_format($activeConnections) }}
            </strong>

            <small>
                Connected water accounts
            </small>

        </div>


        {{-- Payments this month --}}
        <div class="ba-stat">

            <div class="ba-stat-label">
                Payments this month

                <flux:icon.banknotes
                    class="size-4"
                />
            </div>

            <strong class="ba-money">
                KES {{ number_format((float) $monthPayments, 2) }}{{-- display formatting only --}}
            </strong>

            <small>
                Recorded in {{ now()->format('F Y') }}
            </small>

        </div>


        {{-- Disconnected connections --}}
        <div class="ba-stat">

            <div class="ba-stat-label">
                Disconnected connections

                <flux:icon.no-symbol
                    class="size-4"
                />
            </div>

            <strong>
                {{ number_format($disconnectedConnections) }}
            </strong>

            <small>
                Water services currently disconnected
            </small>

        </div>

    </div>


    {{-- =========================================================
        DASHBOARD MIDDLE SECTION
    ========================================================== --}}

    <div class="ba-middle">

        {{-- =====================================================
            METER-READING ACTIVITY
        ====================================================== --}}

        <section class="ba-card ba-activity">

            <div class="ba-cardtop">

                <div>
                    <h2>
                        Meter-reading activity
                    </h2>

                    <p class="ba-subtitle">
                        Readings recorded each day
                    </p>
                </div>


                <span class="ba-pill">
                    Last 7 days
                </span>

            </div>


            <div
                class="ba-chart"
                role="img"
                aria-label="Daily meter readings: {{
                    $dailyCounts
                        ->map(
                            fn ($day) =>
                                $day['label'] . ': ' . $day['count']
                        )
                        ->implode(', ')
                }}"
            >

                {{-- Y axis --}}
                <div
                    class="ba-axis"
                    aria-hidden="true"
                >
                    @foreach (range(4, 0) as $tick)

                        <span>
                            {{ $tick * $axisStep }}
                        </span>

                    @endforeach
                </div>


                {{-- Plot --}}
                <div class="ba-plot">

                    <div
                        class="ba-chart-grid"
                        aria-hidden="true"
                    >
                        @foreach (range(0, 4) as $tick)
                            <i></i>
                        @endforeach
                    </div>


                    <div class="ba-chart-columns">

                        @foreach ($dailyCounts as $day)

                            <div class="ba-chart-column">

                                <div
                                    class="ba-chart-bar"
                                    style="height: {{
                                        $day['count'] / $axisMax * 100
                                    }}%"
                                    title="{{
                                        $day['label']
                                    }}: {{
                                        $day['count']
                                    }} readings"
                                >

                                    @if ($day['count'] > 0)

                                        <span>
                                            {{ $day['count'] }}
                                        </span>

                                    @endif

                                </div>

                            </div>

                        @endforeach

                    </div>

                </div>


                {{-- X axis labels --}}
                <div
                    class="ba-chart-labels"
                    aria-hidden="true"
                >
                    @foreach ($dailyCounts as $day)

                        <span>
                            {{ $day['label'] }}
                        </span>

                    @endforeach
                </div>

            </div>


            @if ($dailyCounts->sum('count') === 0)

                <p class="ba-chart-empty">
                    No readings recorded in the last seven days.
                </p>

            @endif


            <div class="ba-chart-foot">

                <span>
                    {{ $dailyCounts->sum('count') }}
                    readings this week
                </span>


                <a
                    class="ba-link"
                    href="{{ route('readings.record') }}"
                    wire:navigate
                >
                    Record a reading →
                </a>

            </div>

        </section>


        {{-- =====================================================
            SERVICE MANAGEMENT
        ====================================================== --}}

        <section class="ba-card ba-service-compact">

            <div class="ba-cardtop">

                <div>
                    <h2>
                        Service management
                    </h2>

                    <p class="ba-subtitle">
                        Connection tasks and shortcuts
                    </p>
                </div>


                <flux:icon.wrench-screwdriver
                    class="size-5"
                />

            </div>


            <div class="ba-service-status">

                <span class="ba-service-count">
                    {{ $disconnectedConnections }}
                </span>


                <div>

                    <strong>
                        Disconnected connections
                    </strong>

                    <p class="ba-subtitle">
                        {{
                            $disconnectedConnections === 0
                                ? 'No water services are currently disconnected.'
                                : 'Review disconnected services and reconnection requests.'
                        }}
                    </p>

                </div>

            </div>


            <div class="ba-service-actions">

                <a
                    class="ba-quick-action"
                    href="{{ route('admin.service-fees.index') }}"
                    wire:navigate
                >

                    <flux:icon.credit-card
                        class="size-4"
                    />

                    <span>
                        Manage service fees
                    </span>

                    <span aria-hidden="true">
                        →
                    </span>

                </a>


                <a
                    class="ba-quick-action"
                    href="{{ route('admin.reconnections.index') }}"
                    wire:navigate
                >

                    <flux:icon.arrow-path
                        class="size-4"
                    />

                    <span>
                        Reconnections
                    </span>

                    <span aria-hidden="true">
                        →
                    </span>

                </a>

            </div>

        </section>

    </div>


    {{-- =========================================================
        RECENT CONNECTIONS
    ========================================================== --}}

    <section class="ba-card">

        <div class="ba-cardtop">

            <div>

                <h2>
                    Recent connections
                </h2>

                <p class="ba-subtitle">
                    The latest customer water connections
                </p>

            </div>


            <a
                class="ba-link"
                href="{{ route('admin.customers.index') }}"
                wire:navigate
            >
                View customers →
            </a>

        </div>


        <div class="ba-tablewrap">

            <table class="ba-table">

                <thead>
                    <tr>
                        <th>
                            Customer / connection
                        </th>

                        <th>
                            Zone
                        </th>

                        <th>
                            Created
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Action
                        </th>
                    </tr>
                </thead>


                <tbody>

                    @forelse ($recentConnections as $connection)

                        <tr>

                            <td>

                                <strong>
                                    {{
                                        $connection->customer?->name
                                            ?? 'Unavailable customer'
                                    }}
                                </strong>

                                <small>
                                    {{ $connection->connection_number }}
                                </small>

                            </td>


                            <td>
                                {{ $connection->zone ?? '—' }}
                            </td>


                            <td>
                                {{
                                    $connection->created_at?->format(
                                        'j M Y'
                                    ) ?? '—'
                                }}
                            </td>


                            <td>

                                @php
                                    $connectionStatus = strtoupper((string) $connection->status);
                                @endphp

                                @if ($connectionStatus === 'ACTIVE')

                                    <span
                                        class="
                                            inline-flex
                                            rounded-full
                                            border
                                            border-emerald-200
                                            bg-emerald-50
                                            px-2.5 py-1
                                            text-xs
                                            font-semibold
                                            text-emerald-800
                                        "
                                    >
                                        Active
                                    </span>

                                @elseif ($connectionStatus === 'DISCONNECTED')

                                    <span
                                        class="
                                            inline-flex
                                            rounded-full
                                            border
                                            border-red-200
                                            bg-red-50
                                            px-2.5 py-1
                                            text-xs
                                            font-semibold
                                            text-red-800
                                        "
                                    >
                                        Disconnected
                                    </span>

                                @elseif ($connectionStatus === 'PENDING')

                                    <span
                                        class="
                                            inline-flex
                                            rounded-full
                                            border
                                            border-amber-200
                                            bg-amber-50
                                            px-2.5 py-1
                                            text-xs
                                            font-semibold
                                            text-amber-900
                                        "
                                    >
                                        Pending
                                    </span>

                                @else

                                    <span
                                        class="
                                            inline-flex
                                            rounded-full
                                            border
                                            border-zinc-200
                                            bg-zinc-50
                                            px-2.5 py-1
                                            text-xs
                                            font-semibold
                                            text-zinc-600
                                        "
                                    >
                                        {{
                                            ucfirst(
                                                strtolower(
                                                    $connection->status
                                                )
                                            )
                                        }}
                                    </span>

                                @endif

                            </td>


                            <td>

                                <a
                                    class="ba-link"
                                    href="{{ route('admin.customers.index') }}"
                                    wire:navigate
                                >
                                    Manage →
                                </a>

                            </td>

                        </tr>

                    @empty

                        <tr>

                            <td
                                colspan="5"
                                style="
                                    text-align: center;
                                    padding: 35px;
                                    color: var(--ba-muted);
                                "
                            >
                                No connections yet.
                                Add a customer to get started.
                            </td>

                        </tr>

                    @endforelse

                </tbody>

            </table>

        </div>

    </section>

</div>
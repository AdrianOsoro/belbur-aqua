<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <title>
        {{ $title ?? 'Administration' }} · Belbur Aqua
    </title>

    @fonts

    @vite([
        'resources/css/app.css',
        'resources/js/app.js'
    ])

    <link
        rel="stylesheet"
        href="{{ asset('css/aqua-admin.css') }}"
    >
</head>


<body class="ba-admin">

    {{-- =========================================================
        FIXED ADMIN SIDEBAR
    ========================================================== --}}
    <aside class="ba-sidebar">

        {{-- BRAND --}}
        <a
            class="ba-brand"
            href="{{ route('dashboard') }}"
            wire:navigate
        >
            <span class="ba-drop">
                ≈
            </span>

            <span>
                belbur aqua

                <small>
                    ADMINISTRATION
                </small>
            </span>
        </a>


        {{-- NAVIGATION LABEL --}}
        <div class="ba-navlabel">
            WORKSPACE
        </div>


        {{-- =====================================================
            ADMIN NAVIGATION
        ====================================================== --}}
        <nav aria-label="Administration">

            @php
                $items = [
                    [
                        'dashboard',
                        'Overview',
                        'layout-grid'
                    ],

                    [
                        'admin.customers.index',
                        'Customers',
                        'users'
                    ],

                    [
                        'admin.billing.accounts',
                        'Customer accounts',
                        'banknotes'
                    ],

                    [
                        'readings.record',
                        'Meter readings',
                        'clipboard-document-check'
                    ],

                    [
                        'admin.readings.corrections',
                        'Reading corrections',
                        'pencil-square'
                    ],

                    [
                        'admin.payments.record',
                        'Payments',
                        'currency-dollar'
                    ],

                    [
                        'admin.billing.tariffs',
                        'Tariffs',
                        'calculator'
                    ],

                    [
                        'admin.service-fees.index',
                        'Service fees',
                        'credit-card'
                    ],

                    [
                        'admin.disconnections.index',
                        'Disconnections',
                        'no-symbol'
                    ],

                    [
                        'admin.reconnections.index',
                        'Reconnections',
                        'arrow-path'
                    ],
                ];
            @endphp


            @foreach ($items as [$routeName, $label, $icon])

                <a
                    href="{{ route($routeName) }}"
                    wire:navigate

                    class="
                        ba-navitem
                        {{ request()->routeIs($routeName)
                            ? 'is-active'
                            : ''
                        }}
                    "

                    title="{{ $label }}"

                    @if(request()->routeIs($routeName))
                        aria-current="page"
                    @endif
                >

                    <flux:icon
                        :name="$icon"
                        class="size-5"
                    />

                    <span>
                        {{ $label }}
                    </span>

                </a>

            @endforeach

        </nav>


        {{-- =====================================================
            SIDEBAR BOTTOM / USER
        ====================================================== --}}
        <div class="ba-sidebottom">

            <p>
                Your business, flowing smoothly.
            </p>


            <a
                href="{{ route('profile.edit') }}"
                wire:navigate
            >
                <span class="ba-avatar">
                    {{ auth()->user()->initials() }}
                </span>

                <span>
                    {{ auth()->user()->name }}
                </span>
            </a>


            <form
                method="POST"
                action="{{ route('logout') }}"
            >
                @csrf

                <button
                    class="ba-logout"
                    type="submit"
                >
                    Log out
                </button>
            </form>

        </div>

    </aside>


    {{-- =========================================================
        WORKSPACE

        This occupies everything to the right of the sidebar.
    ========================================================== --}}
    <div class="ba-workspace">


        {{-- =====================================================
            TOP APPLICATION HEADER
        ====================================================== --}}
        <header class="ba-header">

            <div class="ba-breadcrumb">

                <span>
                    Workspace
                </span>

                <span class="ba-divider">
                    /
                </span>

                <strong>
                    {{ $title ?? 'Administration' }}
                </strong>

            </div>


            <div class="ba-header-right">

                <span class="ba-pill">
                    <span class="ba-status-dot"></span>

                    Admin workspace
                </span>


                <time id="ba-local-date"></time>


                <span class="ba-avatar">
                    {{ auth()->user()->initials() }}
                </span>

            </div>

        </header>


        {{-- =====================================================
            PAGE CONTENT

            THIS is the important wrapper.

            Previously the slot was inserted directly into
            .ba-workspace, so our data-flux-main CSS selector
            wasn't actually controlling it.

            All Admin pages now receive one predictable,
            full-width content container.
        ====================================================== --}}
        <main class="ba-main">

            {{ $slot }}

        </main>

    </div>

    <script>
    function updateBelburLocalDate() {
        const element = document.getElementById('ba-local-date');

        if (!element) {
            return;
        }

        const now = new Date();

        element.dateTime = now.toISOString();

        element.textContent = new Intl.DateTimeFormat('en-GB', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        }).format(now);
    }

        updateBelburLocalDate();

        document.addEventListener('livewire:navigated', updateBelburLocalDate);
    </script>


    @fluxScripts

</body>
</html>
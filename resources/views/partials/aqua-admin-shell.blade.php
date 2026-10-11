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

        {{-- =====================================================
            CORE SYSTEM
        ====================================================== --}}

        <details class="ba-nav-directory" open>

        <summary class="ba-nav-directory-title ba-module-title">

        <span class="ba-directory-name">
            <flux:icon
                name="squares-2x2"
                class="size-4"
            />

            <span>CORE SYSTEM</span>
        </span>

        <flux:icon
            name="chevron-right"
            class="ba-directory-chevron size-4"
        />

        </summary>


            <div class="ba-nav-directory-content">

                @php
                    $coreItems = [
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
                            'admin.reports.data-health',
                            'Data health',
                            'shield-check'
                        ],
                    ];
                @endphp


                @foreach ($coreItems as [$routeName, $label, $icon])

                    <a
                        href="{{ route($routeName) }}"
                        wire:navigate
                        
                        class="
                            ba-navitem
                            {{
                                request()->routeIs(
                                    $routeName === 'admin.billing.accounts'
                                        ? 'admin.billing.accounts*'
                                        : $routeName
                                )
                                    ? 'is-active'
                                    : ''
                            }}
                        "

                        title="{{ $label }}"

                        @if(
                            request()->routeIs(
                                $routeName === 'admin.billing.accounts'
                                    ? 'admin.billing.accounts*'
                                    : $routeName
                            )
                        )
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


                {{-- SERVICE MANAGEMENT SUBDIRECTORY --}}

                <details
                    class="ba-nav-directory ba-nav-subdirectory"
                    @if(
                        request()->routeIs('admin.service-fees.*') ||
                        request()->routeIs('admin.disconnections.*') ||
                        request()->routeIs('admin.reconnections.*')
                    )
                        open
                    @endif
                >

                    <summary class="ba-nav-directory-title">
                        <span>Service Management</span>

                        <flux:icon
                            name="chevron-right"
                            class="ba-directory-chevron size-4"
                        />
                    </summary>


                    <div class="ba-nav-directory-content">

                        <a
                            href="{{ route('admin.service-fees.index') }}"
                            wire:navigate
                            class="
                                ba-navitem
                                {{
                                    request()->routeIs(
                                        'admin.service-fees.*'
                                    )
                                        ? 'is-active'
                                        : ''
                                }}
                            "
                        >
                            <flux:icon
                                name="credit-card"
                                class="size-5"
                            />

                            <span>Service fees</span>
                        </a>


                        <a
                            href="{{ route('admin.disconnections.index') }}"
                            wire:navigate
                            class="
                                ba-navitem
                                {{
                                    request()->routeIs(
                                        'admin.disconnections.*'
                                    )
                                        ? 'is-active'
                                        : ''
                                }}
                            "
                        >
                            <flux:icon
                                name="no-symbol"
                                class="size-5"
                            />

                            <span>Disconnect service</span>
                        </a>


                        <a
                            href="{{ route('admin.reconnections.index') }}"
                            wire:navigate
                            class="
                                ba-navitem
                                {{
                                    request()->routeIs(
                                        'admin.reconnections.*'
                                    )
                                        ? 'is-active'
                                        : ''
                                }}
                            "
                        >
                            <flux:icon
                                name="arrow-path"
                                class="size-5"
                            />

                            <span>Reconnect service</span>
                        </a>

                    </div>

                </details>

            </div>

        </details>


        {{-- =====================================================
            WATER OPERATIONS
        ====================================================== --}}

        <details class="ba-nav-directory ba-water-directory">

        <summary class="ba-nav-directory-title ba-module-title">

        <span class="ba-directory-name">
            <flux:icon
                name="beaker"
                class="size-4"
            />

            <span>WATER OPERATIONS</span>
        </span>

        <flux:icon
            name="chevron-right"
            class="ba-directory-chevron size-4"
        />

        </summary>


        <div class="ba-module-empty">
            Water operations workspace coming soon
        </div>

        </details>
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
                const element =
                    document.getElementById('ba-local-date');

                if (!element) {
                    return;
                }

                const now = new Date();

                element.dateTime = now.toISOString();

                element.textContent =
                    new Intl.DateTimeFormat('en-GB', {
                        day: 'numeric',
                        month: 'short',
                        year: 'numeric',
                    }).format(now);
            }


            function resetBelburScroll() {
                /*
                * Reset the browser document scroll.
                */
                window.scrollTo({
                    top: 0,
                    left: 0,
                    behavior: 'instant',
                });


                /*
                * Also reset the admin content container in case
                * .ba-main is the element handling scrolling.
                */
                const main =
                    document.querySelector('.ba-main');

                if (main) {
                    main.scrollTo({
                        top: 0,
                        left: 0,
                        behavior: 'instant',
                    });
                }


                /*
                * Reset the workspace as well in case CSS makes
                * this the scrolling container.
                */
                const workspace =
                    document.querySelector('.ba-workspace');

                if (workspace) {
                    workspace.scrollTo({
                        top: 0,
                        left: 0,
                        behavior: 'instant',
                    });
                }
            }


            /*
            * Initial normal page load.
            */
            updateBelburLocalDate();


            /*
            * Runs after every Livewire wire:navigate navigation.
            */
            document.addEventListener(
                'livewire:navigated',
                () => {
                    updateBelburLocalDate();
                    resetBelburScroll();
                }
            );
        </script>


    @fluxScripts

</body>
</html>
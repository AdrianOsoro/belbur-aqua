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
        'resources/css/admin.css',
        'resources/js/app.js'
    ])
</head>


<body class="ba-admin">

    <a href="#ba-main-content" class="ba-skip-link">Skip to content</a>

    <input
        type="checkbox"
        id="ba-sidebar-toggle"
        class="ba-sidebar-toggle"
        hidden
    >

    <label
        for="ba-sidebar-toggle"
        class="ba-sidebar-button"
        aria-label="Toggle navigation"
    >
        ☰
    </label>

    <label
        for="ba-sidebar-toggle"
        class="ba-sidebar-overlay"
        aria-hidden="true"
    ></label>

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
                            'admin.customers.cutover',
                            'Go-live checklist',
                            'clipboard-document-list'
                        ],
                    ];

                    $billingItems = [
                        [
                            'admin.billing.accounts',
                            'Customer accounts',
                            'banknotes'
                        ],

                        [
                            'admin.payments.record',
                            'Payments',
                            'currency-dollar'
                        ],

                        [
                            'admin.billing.run',
                            'Billing run',
                            'calendar-days'
                        ],

                        [
                            'admin.billing.tariffs',
                            'Tariffs',
                            'calculator'
                        ],
                    ];

                    $operationItems = [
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

            </div>

        </details>


        {{-- =====================================================
            BILLING
        ====================================================== --}}

        <details class="ba-nav-directory" open>

        <summary class="ba-nav-directory-title ba-module-title">

        <span class="ba-directory-name">
            <flux:icon name="banknotes" class="size-4" />
            <span>BILLING</span>
        </span>

        <flux:icon name="chevron-right" class="ba-directory-chevron size-4" />

        </summary>

            <div class="ba-nav-directory-content">

                @foreach ($billingItems as [$routeName, $label, $icon])
                    <a href="{{ route($routeName) }}" wire:navigate class="ba-navitem {{ request()->routeIs($routeName === 'admin.billing.accounts' ? 'admin.billing.accounts*' : $routeName) ? 'is-active' : '' }}" title="{{ $label }}">
                        <flux:icon :name="$icon" class="size-5" />
                        <span>{{ $label }}</span>
                    </a>
                @endforeach

            </div>

        </details>


        {{-- =====================================================
            OPERATIONS
        ====================================================== --}}

        <details class="ba-nav-directory" open>

        <summary class="ba-nav-directory-title ba-module-title">

        <span class="ba-directory-name">
            <flux:icon name="wrench-screwdriver" class="size-4" />
            <span>OPERATIONS</span>
        </span>

        <flux:icon name="chevron-right" class="ba-directory-chevron size-4" />

        </summary>

            <div class="ba-nav-directory-content">

                @foreach ($operationItems as [$routeName, $label, $icon])
                    <a href="{{ route($routeName) }}" wire:navigate class="ba-navitem {{ request()->routeIs($routeName) ? 'is-active' : '' }}" title="{{ $label }}">
                        <flux:icon :name="$icon" class="size-5" />
                        <span>{{ $label }}</span>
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
            REPORTS
        ====================================================== --}}

        <details class="ba-nav-directory" open>

        <summary class="ba-nav-directory-title ba-module-title">

        <span class="ba-directory-name">
            <flux:icon name="shield-check" class="size-4" />
            <span>REPORTS</span>
        </span>

        <flux:icon name="chevron-right" class="ba-directory-chevron size-4" />

        </summary>

            <div class="ba-nav-directory-content">
                <a href="{{ route('admin.reports.data-health') }}" wire:navigate class="ba-navitem {{ request()->routeIs('admin.reports.data-health') ? 'is-active' : '' }}" title="Data health">
                    <flux:icon name="shield-check" class="size-5" />
                    <span>Data health</span>
                </a>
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
        <main class="ba-main" id="ba-main-content">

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


    {{-- Toast container --}}
    <div id="ba-toast-container" class="ba-toast-container" aria-live="polite"></div>

    {{-- Shortcuts legend --}}
    <div id="ba-shortcuts" class="ba-shortcuts" hidden>
        <div class="ba-shortcuts__backdrop"></div>
        <div class="ba-shortcuts__panel">
            <h3>Keyboard shortcuts</h3>
            <ul>
                <li><kbd>⌘K</kbd> Command palette</li>
                <li><kbd>N</kbd> Customers</li>
                <li><kbd>R</kbd> Record reading</li>
                <li><kbd>?</kbd> This legend</li>
                <li><kbd>Esc</kbd> Close</li>
            </ul>
        </div>
    </div>

    {{-- Command palette --}}
    <div id="ba-command-palette" class="ba-command-palette" hidden>
        <div class="ba-command-palette__backdrop"></div>
        <div class="ba-command-palette__panel">
            <input
                type="text"
                id="ba-command-input"
                placeholder="Search pages and actions…"
                autocomplete="off"
            >
            <ul id="ba-command-list"></ul>
        </div>
    </div>

    <script>
        (function () {
            const palette = document.getElementById('ba-command-palette');
            const input = document.getElementById('ba-command-input');
            const list = document.getElementById('ba-command-list');

            const commands = [
                { label: 'Overview', url: '/dashboard', keys: 'O' },
                { label: 'Customers', url: '/admin/customers', keys: 'C' },
                { label: 'Customer accounts', url: '/admin/billing/accounts', keys: 'A' },
                { label: 'Meter readings', url: '/readings', keys: 'R' },
                { label: 'Reading corrections', url: '/admin/readings/corrections', keys: '' },
                { label: 'Payments', url: '/admin/payments', keys: 'P' },
                { label: 'Tariffs', url: '/admin/billing/tariffs', keys: '' },
                { label: 'Data health', url: '/admin/reports/data-health', keys: '' },
                { label: 'Import customers', url: '/admin/customers/import', keys: '' },
                { label: 'New customer', url: '/admin/customers', keys: 'N' },
            ];

            function render(filter) {
                const q = (filter || '').toLowerCase();
                list.innerHTML = '';
                commands
                    .filter(c => c.label.toLowerCase().includes(q))
                    .forEach(c => {
                        const li = document.createElement('li');
                        li.innerHTML = '<button type="button" data-url="' + c.url + '">' +
                            c.label + (c.keys ? ' <kbd>' + c.keys + '</kbd>' : '') + '</button>';
                        li.querySelector('button').addEventListener('click', () => {
                            window.location.href = c.url;
                        });
                        list.appendChild(li);
                    });
            }

            function openPalette() {
                palette.hidden = false;
                input.value = '';
                render('');
                setTimeout(() => input.focus(), 10);
            }

            function closePalette() {
                palette.hidden = true;
            }

            document.addEventListener('keydown', (e) => {
                if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    if (palette.hidden) openPalette(); else closePalette();
                } else if (e.key === 'Escape') {
                    closePalette();
                } else if (!palette.hidden) {
                    return;
                } else if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') {
                    return;
                } else if (e.key.toLowerCase() === 'n') {
                    window.location.href = '/admin/customers';
                } else if (e.key.toLowerCase() === 'r') {
                    window.location.href = '/readings';
                }
            });

            input.addEventListener('input', (e) => render(e.target.value));
            palette.querySelector('.ba-command-palette__backdrop').addEventListener('click', closePalette);
        })();
    </script>

    <script>
        (function () {
            const container = document.getElementById('ba-toast-container');
            window.baToast = function (message, type) {
                type = type || 'success';
                const toast = document.createElement('div');
                toast.className = 'ba-toast ba-toast--' + type;
                toast.textContent = message;
                container.appendChild(toast);
                requestAnimationFrame(() => toast.classList.add('is-visible'));
                setTimeout(() => {
                    toast.classList.remove('is-visible');
                    setTimeout(() => toast.remove(), 250);
                }, 3200);
            };

            document.addEventListener('livewire:init', () => {
                Livewire.on('toast', (payload) => {
                    const data = Array.isArray(payload) ? payload[0] : payload;
                    window.baToast(data.message || data, data.type || 'success');
                });
            });
        })();
    </script>

    <script>
        (function () {
            const el = document.getElementById('ba-shortcuts');
            document.addEventListener('keydown', (e) => {
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
                if (e.key === '?') { e.preventDefault(); el.hidden = false; }
                else if (e.key === 'Escape') { el.hidden = true; }
            });
            el.querySelector('.ba-shortcuts__backdrop').addEventListener('click', () => el.hidden = true);
        })();
    </script>

    <script>
        function baUpdateAriaCurrent() {
            document.querySelectorAll('.ba-navitem').forEach(el => {
                el.removeAttribute('aria-current');
                if (el.classList.contains('is-active')) {
                    el.setAttribute('aria-current', 'page');
                }
            });
        }
        document.addEventListener('DOMContentLoaded', baUpdateAriaCurrent);
        document.addEventListener('livewire:navigated', baUpdateAriaCurrent);
    </script>

    @fluxScripts

</body>
</html>
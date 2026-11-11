<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <title>
        {{ \App\Support\AdminNavigation::current()['label'] ?? ($title ?? 'Administration') }} · Belbur Aqua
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
        <a class="ba-brand" href="{{ route('dashboard') }}" wire:navigate>
            <img src="{{ asset('images/brand/logo-reversed.png') }}" alt="Belbur Aqua Limited" width="188" height="51" class="ba-brand-logo">
        </a>

        <nav class="ba-nav" aria-label="Main navigation">
            @foreach (\App\Support\AdminNavigation::groups() as $group)
                <div class="ba-navgroup">
                    <p class="ba-navgroup-label">{{ $group['label'] }}</p>
                    @foreach ($group['items'] as $item)
                        @php
                            $isActive = request()->routeIs(...$item['active']);
                        @endphp
                        <a href="{{ route($item['route']) }}" wire:navigate
                            class="ba-navitem {{ $isActive ? 'is-active' : '' }}"
                            @if ($isActive) aria-current="page" @endif>
                            <flux:icon :name="$item['icon']" class="size-5" />
                            <span>{{ $item['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            @endforeach
        </nav>

        {{-- =====================================================
            SIDEBAR BOTTOM / USER
        ====================================================== --}}
        <div class="ba-sidebottom">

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

            @php
                $current = \App\Support\AdminNavigation::current();
            @endphp
            <div class="ba-breadcrumb">
                <span>{{ $current['group'] ?? 'Belbur Aqua' }}</span>
                <span class="ba-divider" aria-hidden="true">/</span>
                <strong>{{ $current['label'] ?? ($title ?? 'Administration') }}</strong>
            </div>


            <div class="ba-header-right">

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

    @php
        $paletteCommands = [];
        foreach (\App\Support\AdminNavigation::groups() as $paletteGroup) {
            foreach ($paletteGroup['items'] as $paletteItem) {
                $paletteCommands[] = ['label' => $paletteItem['label'], 'url' => route($paletteItem['route'], absolute: false), 'keys' => ''];
            }
        }
    @endphp
    <script>
        (function () {
            const palette = document.getElementById('ba-command-palette');
            const input = document.getElementById('ba-command-input');
            const list = document.getElementById('ba-command-list');

            const commands = @json($paletteCommands);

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
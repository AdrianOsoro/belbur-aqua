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

    @include('partials.force-light')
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
            @php
                $navBadges = \App\Support\AdminNavigation::badges();
                $navBadgeTitles = \App\Support\AdminNavigation::badgeTitles();
            @endphp
            @foreach (\App\Support\AdminNavigation::groups() as $group)
                @php
                    $groupActive = collect($group['items'])->contains(fn ($item) => request()->routeIs(...$item['active']));
                @endphp
                {{-- Rarely used groups fold away so daily work fits on a laptop screen; they open when one of their pages is current. --}}
                <details class="ba-navgroup" @if (! ($group['collapsible'] ?? false) || $groupActive) open @endif
                    @if ($group['collapsible'] ?? false) data-collapsible @endif>
                    <summary class="ba-navgroup-label">{{ $group['label'] }}</summary>
                    @foreach ($group['items'] as $item)
                        @php
                            $isActive = request()->routeIs(...$item['active']);
                        @endphp
                        <a href="{{ route($item['route']) }}" wire:navigate
                            class="ba-navitem {{ $isActive ? 'is-active' : '' }}"
                            @if ($isActive) aria-current="page" @endif>
                            <flux:icon :name="$item['icon']" class="size-5" />
                            <span>{{ $item['label'] }}</span>
                            @if ($navBadges[$item['route']] ?? 0)
                                <em class="ba-navbadge" title="{{ $navBadgeTitles[$item['route']] ?? $navBadges[$item['route']].' waiting' }}">{{ $navBadges[$item['route']] > 99 ? '99+' : $navBadges[$item['route']] }}<span class="sr-only"> waiting</span></em>
                            @endif
                        </a>
                    @endforeach
                </details>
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
            @php
                $sectionTabs = \App\Support\AdminNavigation::tabs();
                $tabCounts = $sectionTabs === [] ? [] : \App\Support\AdminNavigation::routeCounts();
            @endphp
            <div class="ba-breadcrumb">
                <span>{{ $current['group'] ?? 'Belbur Aqua' }}</span>
                <span class="ba-divider" aria-hidden="true">/</span>
                @if ($sectionTabs === [])
                    <strong>{{ $current['label'] ?? ($title ?? 'Administration') }}</strong>
                @else
                    {{-- Pages grouped under one menu item switch here, in the header, so the page keeps the full width. --}}
                    <nav class="ba-section-tabs" aria-label="{{ $current['group'] ?? 'Section' }} pages">
                        @foreach ($sectionTabs as $tab)
                            <a href="{{ route($tab['route']) }}" wire:navigate @class(['ba-section-tab', 'is-active' => $tab['active']]) @if ($tab['active']) aria-current="page" @endif>{{ $tab['label'] }}@if ($tabCounts[$tab['route']] ?? 0)<em class="ba-section-count" title="{{ $tabCounts[$tab['route']] }} waiting">{{ $tabCounts[$tab['route']] > 99 ? '99+' : $tabCounts[$tab['route']] }}<span class="sr-only"> waiting</span></em>@endif</a>
                        @endforeach
                    </nav>
                @endif
            </div>


            <div class="ba-header-right">

                <time id="ba-local-date">{{ \App\Support\BusinessDate::today()->format('j M Y') }}</time>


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
        @include('partials.offline-banner')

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
                        // The business day, not the device's: a phone or laptop set to another
                        // time zone must not show tomorrow's (or yesterday's) date.
                        timeZone: @js(\App\Support\BusinessDate::timezone()),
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
                <li><kbd>⌘K</kbd> or <kbd>/</kbd> Find a customer or page</li>
                <li><kbd>N</kbd> Customers</li>
                <li><kbd>R</kbd> Record reading</li>
                <li><kbd>←</kbd> <kbd>→</kbd> Previous / next customer (on a customer's page)</li>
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
                placeholder="Find a customer, or go to a page…"
                aria-label="Find a customer or page"
                autocomplete="off"
            >
            <ul id="ba-command-list"></ul>
        </div>
    </div>

    @php
        $paletteCommands = [];
        foreach (\App\Support\AdminNavigation::groups() as $paletteGroup) {
            foreach ($paletteGroup['items'] as $paletteItem) {
                // Every page stays findable by name, including those behind a tab.
                foreach ($paletteItem['tabs'] ?? [['route' => $paletteItem['route'], 'label' => $paletteItem['label']]] as $paletteTab) {
                    $paletteCommands[] = ['label' => $paletteTab['label'], 'url' => route($paletteTab['route'], absolute: false), 'keys' => ''];
                }
            }
        }
    @endphp
    <script>
        (function () {
            // Listeners live on document, which survives wire:navigate; attach them once.
            if (window.__baPalette) return;
            window.__baPalette = true;

            const commands = @json($paletteCommands);
            const lookupUrl = @json(route('admin.customers.lookup', absolute: false));
            const el = id => document.getElementById(id);
            let request = 0;
            let timer = null;

            function go(url) {
                closePalette();
                if (window.Livewire?.navigate) window.Livewire.navigate(url); else window.location.href = url;
            }

            function heading(text) {
                const li = document.createElement('li');
                li.className = 'ba-command-palette__heading';
                li.textContent = text;
                return li;
            }

            function item(label, detail, url) {
                const li = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                const strong = document.createElement('span');
                strong.textContent = label;
                button.appendChild(strong);
                if (detail) {
                    const small = document.createElement('small');
                    small.textContent = detail;
                    button.appendChild(small);
                }
                button.addEventListener('click', () => go(url));
                li.appendChild(button);
                return li;
            }

            function render(filter, customers, recent) {
                const list = el('ba-command-list');
                const q = (filter || '').toLowerCase().trim();
                list.innerHTML = '';
                if (customers.length) {
                    list.appendChild(heading(recent ? 'Recent customers' : 'Customers'));
                    customers.forEach(c => list.appendChild(item(c.name, c.detail, c.url)));
                }
                const pages = commands.filter(c => c.label.toLowerCase().includes(q));
                if (pages.length) {
                    list.appendChild(heading('Pages'));
                    pages.forEach(c => list.appendChild(item(c.label, '', c.url)));
                }
                if (!list.children.length) list.appendChild(heading('Nothing matches'));
            }

            async function search(term) {
                const mine = ++request;
                render(term, [], false);
                try {
                    const response = await fetch(lookupUrl + '?q=' + encodeURIComponent(term), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    if (!response.ok || mine !== request) return;
                    const data = await response.json();
                    if (mine === request) render(term, data.customers || [], data.recent);
                } catch (_) { /* offline: pages still listed */ }
            }

            function openPalette() {
                el('ba-command-palette').hidden = false;
                el('ba-command-input').value = '';
                search('');
                setTimeout(() => el('ba-command-input').focus(), 10);
            }

            function closePalette() {
                const palette = el('ba-command-palette');
                if (palette) palette.hidden = true;
            }

            document.addEventListener('keydown', (e) => {
                const palette = el('ba-command-palette');
                if (!palette) return;
                if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    if (palette.hidden) openPalette(); else closePalette();
                } else if (e.key === 'Escape') {
                    closePalette();
                } else if (!palette.hidden) {
                    if (e.key === 'Enter' && e.target.id === 'ba-command-input') {
                        e.preventDefault();
                        el('ba-command-list').querySelector('button')?.click();
                    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                        e.preventDefault();
                        const buttons = [...el('ba-command-list').querySelectorAll('button')];
                        const at = buttons.indexOf(document.activeElement);
                        const next = e.key === 'ArrowDown' ? Math.min(at + 1, buttons.length - 1) : at - 1;
                        (next < 0 ? el('ba-command-input') : buttons[next])?.focus();
                    }
                } else if (e.target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName) || e.metaKey || e.ctrlKey || e.altKey) {
                    return;
                } else if (e.key === '/') {
                    e.preventDefault();
                    openPalette();
                } else if (e.key.toLowerCase() === 'n') {
                    go('/admin/customers');
                } else if (e.key.toLowerCase() === 'r') {
                    go('/readings');
                }
            });

            document.addEventListener('input', (e) => {
                if (e.target.id !== 'ba-command-input') return;
                clearTimeout(timer);
                timer = setTimeout(() => search(e.target.value), 200);
            });
            document.addEventListener('click', (e) => {
                if (e.target.classList?.contains('ba-command-palette__backdrop')) closePalette();
            });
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
            if (window.__baShortcuts) return;
            window.__baShortcuts = true;
            const legend = () => document.getElementById('ba-shortcuts');
            document.addEventListener('keydown', (e) => {
                if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
                if (e.key === '?' && legend()) { e.preventDefault(); legend().hidden = false; }
                else if (e.key === 'Escape' && legend()) { legend().hidden = true; }
            });
            document.addEventListener('click', (e) => {
                if (e.target.classList?.contains('ba-shortcuts__backdrop') && legend()) legend().hidden = true;
            });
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
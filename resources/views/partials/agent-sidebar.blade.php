{{--
    Meter agent layout. Agents only record readings, often outdoors on a phone, so this is a
    light theme with one top bar: the brand, the one task, and the account menu.
    Administrators use partials.aqua-admin-shell.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>

    <body class="min-h-screen bg-[#f5f7fb] text-[#13294b]">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-white focus:px-4 focus:py-2 focus:shadow">
            Skip to content
        </a>

        <flux:header class="border-b border-zinc-200 bg-white">
            <a href="{{ route('dashboard') }}" class="ba-tap-button me-4 flex shrink-0 items-center" wire:navigate>
                <img src="{{ asset('images/brand/mark.png') }}" alt="Belbur Aqua Limited" width="36" height="36" class="size-9 sm:hidden">
                <img src="{{ asset('images/brand/logo.png') }}" alt="Belbur Aqua Limited" width="148" height="40" class="hidden h-10 w-auto sm:block">
            </a>

            <flux:navbar class="-mb-px">
                <flux:navbar.item
                    icon="clipboard-document-check"
                    :href="route('readings.record')"
                    :current="request()->routeIs('readings.record')"
                    class="ba-tap-button"
                    wire:navigate
                >
                    <span class="sm:hidden">{{ __('Readings') }}</span><span class="max-sm:hidden">{{ __('Record reading') }}</span>
                </flux:navbar.item>
                <flux:navbar.item
                    icon="arrow-up-circle"
                    :href="route('readings.source')"
                    :current="request()->routeIs('readings.source')"
                    class="ba-tap-button"
                    wire:navigate
                >
                    <span class="sm:hidden">{{ __('Source') }}</span><span class="max-sm:hidden">{{ __('Source meters') }}</span>
                </flux:navbar.item>
            </flux:navbar>

            <flux:spacer />

            <flux:dropdown position="bottom" align="end">
                <flux:profile :initials="auth()->user()->initials()" icon-trailing="chevron-down" class="ba-tap-button" />

                <flux:menu>
                    <div class="px-2 py-1.5 text-sm leading-tight">
                        <div class="truncate font-semibold">{{ auth()->user()->name }}</div>
                        <div class="truncate text-xs text-zinc-500">{{ auth()->user()->email }}</div>
                    </div>

                    <flux:menu.separator />

                    <flux:menu.item :href="route('profile.edit')" icon="user-circle" wire:navigate>
                        {{ __('Your account') }}
                    </flux:menu.item>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">
                            {{ __('Log Out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        @include('partials.offline-banner')

        <main id="main-content" tabindex="-1">
            {{ $slot }}
        </main>

        @include('partials.toasts')

        @fluxScripts
    </body>
</html>

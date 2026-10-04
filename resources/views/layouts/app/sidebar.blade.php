<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>

    <body class="min-h-screen bg-white dark:bg-zinc-800">

        <flux:sidebar
            sticky
            stashable
            class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900"
        >

            {{-- Mobile close button --}}
            <flux:sidebar.toggle
                class="lg:hidden"
                icon="x-mark"
            />


            {{-- Brand --}}
            <a
                href="{{ route('dashboard') }}"
                class="me-5 flex items-center space-x-2 rtl:space-x-reverse"
                wire:navigate
            >
                <x-app-logo />
            </a>


            <flux:navlist variant="outline">

                {{-- =================================================
                     ADMIN
                ================================================== --}}
                @if (auth()->user()?->role === 'ADMIN')

                    {{-- OVERVIEW --}}
                    <flux:sidebar.group
                        :heading="__('Overview')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="home"
                            :href="route('dashboard')"
                            :current="request()->routeIs('dashboard')"
                            wire:navigate
                        >
                            {{ __('Dashboard') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- CUSTOMERS --}}
                    <flux:sidebar.group
                        :heading="__('Customers')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="users"
                            :href="route('admin.customers.index')"
                            :current="request()->routeIs('admin.customers.*')"
                            wire:navigate
                        >
                            {{ __('Customers') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="banknotes"
                            :href="route('admin.billing.accounts')"
                            :current="request()->routeIs('admin.billing.accounts')"
                            wire:navigate
                        >
                            {{ __('Customer Accounts') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- BILLING --}}
                    <flux:sidebar.group
                        :heading="__('Billing')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="clipboard-document-check"
                            :href="route('readings.record')"
                            :current="request()->routeIs('readings.record')"
                            wire:navigate
                        >
                            {{ __('Record Reading') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="pencil-square"
                            :href="route('admin.readings.corrections')"
                            :current="request()->routeIs('admin.readings.corrections')"
                            wire:navigate
                        >
                            {{ __('Reading Corrections') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="currency-dollar"
                            :href="route('admin.payments.record')"
                            :current="request()->routeIs('admin.payments.record')"
                            wire:navigate
                        >
                            {{ __('Payments') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="calculator"
                            :href="route('admin.billing.tariffs')"
                            :current="request()->routeIs('admin.billing.tariffs')"
                            wire:navigate
                        >
                            {{ __('Tariffs') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- SERVICE MANAGEMENT --}}
                    <flux:sidebar.group
                        :heading="__('Service Management')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="credit-card"
                            :href="route('admin.service-fees.index')"
                            :current="request()->routeIs('admin.service-fees.*')"
                            wire:navigate
                        >
                            {{ __('New Service Fees') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="no-symbol"
                            :href="route('admin.disconnections.index')"
                            :current="request()->routeIs('admin.disconnections.*')"
                            wire:navigate
                        >
                            {{ __('Disconnections') }}
                        </flux:sidebar.item>


                        <flux:sidebar.item
                            icon="arrow-path"
                            :href="route('admin.reconnections.index')"
                            :current="request()->routeIs('admin.reconnections.*')"
                            wire:navigate
                        >
                            {{ __('Reconnections') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- WATER OPERATIONS --}}
                    <flux:sidebar.group
                        :heading="__('Water Operations')"
                        class="grid"
                    >
                        <div class="px-3 py-2 text-xs text-zinc-500 dark:text-zinc-400">
                            Source meters and water balance coming soon.
                        </div>
                    </flux:sidebar.group>


                {{-- =================================================
                     METER AGENT
                ================================================== --}}
                @else

                    <flux:sidebar.group
                        :heading="__('Overview')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="home"
                            :href="route('dashboard')"
                            :current="request()->routeIs('dashboard')"
                            wire:navigate
                        >
                            {{ __('Dashboard') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    <flux:sidebar.group
                        :heading="__('Meter Readings')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="clipboard-document-check"
                            :href="route('readings.record')"
                            :current="request()->routeIs('readings.record')"
                            wire:navigate
                        >
                            {{ __('Record Reading') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                @endif

            </flux:navlist>


            <flux:spacer />


            {{-- USER MENU --}}
            <flux:dropdown
                position="top"
                align="start"
                class="max-lg:hidden"
            >
                <flux:profile
                    :name="auth()->user()->name"
                    :initials="auth()->user()->initials()"
                    icon:trailing="chevrons-up-down"
                />

                <flux:menu>

                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">

                                <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                                    <span class="flex h-full w-full items-center justify-center rounded-lg bg-neutral-200 text-black dark:bg-neutral-700 dark:text-white">
                                        {{ auth()->user()->initials() }}
                                    </span>
                                </span>

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <span class="truncate font-semibold">
                                        {{ auth()->user()->name }}
                                    </span>

                                    <span class="truncate text-xs">
                                        {{ auth()->user()->email }}
                                    </span>
                                </div>

                            </div>
                        </div>
                    </flux:menu.radio.group>


                    <flux:menu.separator />


                    <flux:menu.item
                        :href="route('profile.edit')"
                        icon="cog"
                        wire:navigate
                    >
                        {{ __('Settings') }}
                    </flux:menu.item>


                    <flux:menu.separator />


                    <form
                        method="POST"
                        action="{{ route('logout') }}"
                        class="w-full"
                    >
                        @csrf

                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full"
                        >
                            {{ __('Log Out') }}
                        </flux:menu.item>
                    </form>

                </flux:menu>
            </flux:dropdown>

        </flux:sidebar>


        {{-- MOBILE HEADER --}}
        <flux:header class="lg:hidden">

            <flux:sidebar.toggle
                class="lg:hidden"
                icon="bars-2"
                inset="left"
            />

            <flux:spacer />


            <flux:dropdown
                position="top"
                align="end"
            >
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />


                <flux:menu>

                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">

                                <span class="relative flex h-8 w-8 shrink-0 overflow-hidden rounded-lg">
                                    <span class="flex h-full w-full items-center justify-center rounded-lg bg-neutral-200 text-black dark:bg-neutral-700 dark:text-white">
                                        {{ auth()->user()->initials() }}
                                    </span>
                                </span>

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <span class="truncate font-semibold">
                                        {{ auth()->user()->name }}
                                    </span>

                                    <span class="truncate text-xs">
                                        {{ auth()->user()->email }}
                                    </span>
                                </div>

                            </div>
                        </div>
                    </flux:menu.radio.group>


                    <flux:menu.separator />


                    <flux:menu.item
                        :href="route('profile.edit')"
                        icon="cog"
                        wire:navigate
                    >
                        {{ __('Settings') }}
                    </flux:menu.item>


                    <flux:menu.separator />


                    <form
                        method="POST"
                        action="{{ route('logout') }}"
                        class="w-full"
                    >
                        @csrf

                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full"
                        >
                            {{ __('Log Out') }}
                        </flux:menu.item>
                    </form>

                </flux:menu>
            </flux:dropdown>

        </flux:header>


        {{ $slot }}

        @fluxScripts

    </body>
</html>
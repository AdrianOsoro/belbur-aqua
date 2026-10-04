<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>

    <body class="min-h-screen bg-white dark:bg-zinc-800">

        <flux:sidebar
            sticky
            collapsible="mobile"
            class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900"
        >
            <flux:sidebar.header>
                <x-app-logo
                    :sidebar="true"
                    href="{{ route('dashboard') }}"
                    wire:navigate
                />

                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>


            <flux:sidebar.nav>

                {{-- =====================================================
                     OVERVIEW
                ====================================================== --}}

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


                {{-- =====================================================
                     ADMIN NAVIGATION
                ====================================================== --}}

                @if (auth()->user()->role === 'ADMIN')

                    {{-- Customers --}}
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
                            icon="document-text"
                            :href="route('admin.billing.accounts')"
                            :current="request()->routeIs('admin.billing.accounts')"
                            wire:navigate
                        >
                            {{ __('Customer Accounts') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- Billing --}}
                    <flux:sidebar.group
                        :heading="__('Billing')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="calculator"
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
                            icon="banknotes"
                            :href="route('admin.payments.record')"
                            :current="request()->routeIs('admin.payments.record')"
                            wire:navigate
                        >
                            {{ __('Payments') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>


                    {{-- Connections --}}
                    <flux:sidebar.group
                        :heading="__('Connections')"
                        class="grid"
                    >
                        {{--
                            These pages are coming next.

                            We will enable them when their routes exist.

                        <flux:sidebar.item
                            icon="credit-card"
                            :href="route('admin.connection-fees.index')"
                            :current="request()->routeIs('admin.connection-fees.*')"
                            wire:navigate
                        >
                            {{ __('Connection Fees') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item
                            icon="no-symbol"
                            :href="route('admin.disconnections.index')"
                            :current="request()->routeIs('admin.disconnections.*')"
                            wire:navigate
                        >
                            {{ __('Disconnections') }}
                        </flux:sidebar.item>
                        --}}

                        <div
                            class="px-3 py-2 text-xs text-zinc-400 dark:text-zinc-500"
                        >
                            Connection management coming next
                        </div>
                    </flux:sidebar.group>


                    {{-- Water Operations --}}
                    <flux:sidebar.group
                        :heading="__('Water Operations')"
                        class="grid"
                    >
                        <div
                            class="px-3 py-2 text-xs text-zinc-400 dark:text-zinc-500"
                        >
                            Source meters and water balance coming soon
                        </div>
                    </flux:sidebar.group>

                @else

                    {{-- =================================================
                         METER AGENT NAVIGATION
                    ================================================== --}}

                    <flux:sidebar.group
                        :heading="__('Meter Readings')"
                        class="grid"
                    >
                        <flux:sidebar.item
                            icon="calculator"
                            :href="route('readings.record')"
                            :current="request()->routeIs('readings.record')"
                            wire:navigate
                        >
                            {{ __('Record Reading') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                @endif

            </flux:sidebar.nav>


            <flux:spacer />


            {{-- =========================================================
                 USER AREA
            ========================================================== --}}

            <flux:sidebar.nav>
                <flux:sidebar.item
                    icon="cog-6-tooth"
                    :href="route('profile.edit')"
                    :current="request()->routeIs('profile.*')"
                    wire:navigate
                >
                    {{ __('Account Settings') }}
                </flux:sidebar.item>
            </flux:sidebar.nav>


            <x-desktop-user-menu
                class="hidden lg:block"
                :name="auth()->user()->name"
            />

        </flux:sidebar>


        {{-- =============================================================
             MOBILE HEADER
        ============================================================== --}}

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

                            <div
                                class="flex items-center gap-2 px-1 py-1.5 text-start text-sm"
                            >
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div
                                    class="grid flex-1 text-start text-sm leading-tight"
                                >
                                    <flux:heading class="truncate">
                                        {{ auth()->user()->name }}
                                    </flux:heading>

                                    <flux:text class="truncate">
                                        {{ auth()->user()->email }}
                                    </flux:text>

                                    <flux:text
                                        class="truncate text-xs text-zinc-500"
                                    >
                                        {{ auth()->user()->role === 'ADMIN'
                                            ? 'Administrator'
                                            : 'Meter Agent' }}
                                    </flux:text>
                                </div>
                            </div>

                        </div>
                    </flux:menu.radio.group>


                    <flux:menu.separator />


                    <flux:menu.radio.group>
                        <flux:menu.item
                            :href="route('profile.edit')"
                            icon="cog"
                            wire:navigate
                        >
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>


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
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>

                </flux:menu>
            </flux:dropdown>

        </flux:header>


        {{ $slot }}


        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist


        @fluxScripts

    </body>
</html>
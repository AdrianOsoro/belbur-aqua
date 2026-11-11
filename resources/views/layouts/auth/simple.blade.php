{{-- Sign-in and account pages: the company logo on a calm light page, one card for the form. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-[#f5f7fb] text-[#13294b] antialiased">
        <div class="flex min-h-svh flex-col">
            {{-- A thin navy band ties the page to the app's navigation frame. --}}
            <div class="h-1.5 bg-[#0b1a3a]" aria-hidden="true"></div>

            <main class="flex flex-1 flex-col items-center justify-center gap-8 px-4 py-10 sm:px-6">
                <a href="{{ route('home') }}" class="block" wire:navigate>
                    <img src="{{ asset('images/brand/logo.png') }}" alt="Belbur Aqua Limited" width="260" height="70" class="h-auto w-56 sm:w-64">
                </a>

                <div class="w-full max-w-sm rounded-2xl border border-zinc-200 bg-white px-6 py-8 shadow-sm sm:px-8">
                    <div class="flex flex-col gap-6">
                        {{ $slot }}
                    </div>
                </div>

                <p class="text-center text-xs text-zinc-500">Staff access only · Belbur Aqua Limited</p>
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>

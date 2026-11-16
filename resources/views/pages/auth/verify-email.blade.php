<x-layouts::auth :title="__('Email verification')">
    <div class="mt-4 flex flex-col gap-6">
        @if (\App\Support\SystemHealth::emailWorks())
            <flux:text class="text-center">
                {{ __('Confirm your email address with the link we emailed to you.') }}
            </flux:text>
        @else
            {{-- (Email is not set up on this server yet: a resend button would promise an email that never comes.) --}}
            <x-ui.notice variant="info">{{ __('Emails are not set up on this system yet, so no confirmation email can be sent. Ask an administrator to confirm your account.') }}</x-ui.notice>
        @endif

        @if (session('status') == 'verification-link-sent')
            <x-ui.notice>{{ __('A new confirmation link has been sent to your email address.') }}</x-ui.notice>
        @endif

        <div class="flex flex-col items-center justify-between space-y-3">
            @if (\App\Support\SystemHealth::emailWorks())
                <form method="POST" action="{{ route('verification.send') }}">
                    @csrf
                    <flux:button type="submit" variant="primary" class="w-full">
                        {{ __('Send the confirmation email again') }}
                    </flux:button>
                </form>
            @endif

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button variant="ghost" type="submit" class="text-sm cursor-pointer" data-test="logout-button">
                    {{ __('Sign out') }}
                </flux:button>
            </form>
        </div>
    </div>
</x-layouts::auth>

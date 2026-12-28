<?php

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use PasswordValidationRules;

    public string $name = '';
    public string $email = '';
    public string $current_password = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();
        $this->email = mb_strtolower(trim($this->email)); // as it is saved, so the check for another user's sees it

        try {
            $validated = $this->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', 'not_regex:/\.invalid$/i', Rule::unique(User::class)->ignore($user->id)],
            ]);

            if ($validated['email'] !== $user->email) {
                $this->validate(['current_password' => $this->currentPasswordRules()]);
            }
        } finally {
            $this->reset('current_password');
        }

        $user->fill($validated);

        // The current password was checked above, so the new address counts as verified, the same as
        // when an administrator sets it on the Staff page. Clearing it would lock the user out: every
        // page needs a verified email, and this app does not send verification emails.
        $oldEmail = $user->getOriginal('email');
        if ($user->isDirty('email')) {
            $user->email_verified_at = now();
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $oldEmail) {
            $emailChanged = $user->isDirty('email');
            $user->save();
            if ($emailChanged) {
                \App\Support\ActivityLog::record('email changed', $user, ['email' => [$oldEmail, $user->email]], 'Changed their own sign-in email.');
            }
        });

        $this->dispatch('toast', message: __('Profile updated.'), type: 'success');
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Your name, and the email address you sign in with.')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        @if (\App\Support\SystemHealth::emailWorks())
                            <flux:text class="mt-4">
                                {{ __('This email address has not been confirmed yet.') }}
                                <flux:link class="ba-tap cursor-pointer text-sm" wire:click.prevent="resendVerificationNotification">
                                    {{ __('Send the confirmation email again') }}
                                </flux:link>
                            </flux:text>

                            @if (session('status') === 'verification-link-sent')
                                <x-ui.notice class="mt-2">{{ __('A new confirmation link has been sent to your email address.') }}</x-ui.notice>
                            @endif
                        @else
                            {{-- (Email is not set up on this server yet: a resend link would promise an email that never comes.) --}}
                            <flux:text class="mt-4">{{ __('This email address has not been confirmed yet. Emails are not set up on this system yet, so no confirmation email can be sent.') }}</flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <flux:input
                wire:model="current_password"
                :label="__('Current password')"
                :description="__('Needed only if you change your email address.')"
                type="password"
                autocomplete="current-password"
                viewable
            />

            <div class="flex items-center gap-4">
                <flux:button variant="primary" type="submit" data-test="update-profile-button">
                    {{ __('Save') }}
                </flux:button>
            </div>
        </form>

        {{-- Staff accounts are not self-deleted: payments and readings must keep who recorded them.
             An administrator deactivates a user instead. --}}
    </x-pages::settings.layout>
</section>

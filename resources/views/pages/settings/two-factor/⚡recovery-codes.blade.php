<?php

use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    /** @var list<string> */
    #[Locked]
    public array $recoveryCodes = [];

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->loadRecoveryCodes();
    }

    /**
     * Generate new recovery codes for the user.
     */
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generateNewRecoveryCodes): void
    {
        if (! \App\Support\FreshPassword::confirmed()) {
            $this->redirectRoute('password.confirm');

            return;
        }
        $generateNewRecoveryCodes(auth()->user());

        $this->loadRecoveryCodes();
        \Flux\Flux::modal('confirm-regenerate-recovery-codes')->close();
        $this->dispatch('toast', message: __('New recovery codes made. Save them now: the old ones no longer work.'), type: 'success');
    }

    /**
     * Load the recovery codes for the user.
     */
    private function loadRecoveryCodes(): void
    {
        $user = auth()->user();

        if ($user->hasEnabledTwoFactorAuthentication() && $user->two_factor_recovery_codes) {
            try {
                $this->recoveryCodes = json_decode(decrypt($user->two_factor_recovery_codes), true);
            } catch (Exception) {
                $this->addError('recoveryCodes', 'Failed to load recovery codes');

                $this->recoveryCodes = [];
            }
        }
    }
}; ?>

<div
    class="py-6 space-y-6 border shadow-sm rounded-xl border-zinc-200"
    wire:cloak
    x-data="{ showRecoveryCodes: false }"
>
    <div class="px-6 space-y-2">
        <div class="flex items-center gap-2">
            <flux:icon.lock-closed variant="outline" class="size-4"/>
            <flux:heading size="lg" level="3">{{ __('Recovery codes') }}</flux:heading>
        </div>
        <flux:text variant="subtle">
            {{ __('If you lose your phone, sign in with one of these instead of the app code. Keep them somewhere safe, away from your phone.') }}
        </flux:text>
    </div>

    <div class="px-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <flux:button
                x-show="!showRecoveryCodes"
                icon="eye"
                icon:variant="outline"
                variant="primary"
                @click="showRecoveryCodes = true;"
                aria-expanded="false"
                aria-controls="recovery-codes-section"
            >
                {{ __('View recovery codes') }}
            </flux:button>

            <flux:button
                x-show="showRecoveryCodes"
                icon="eye-slash"
                icon:variant="outline"
                variant="primary"
                @click="showRecoveryCodes = false"
                aria-expanded="true"
                aria-controls="recovery-codes-section"
            >
                {{ __('Hide recovery codes') }}
            </flux:button>

            @if (filled($recoveryCodes))
                <flux:modal.trigger name="confirm-regenerate-recovery-codes">
                    <flux:button x-show="showRecoveryCodes" icon="arrow-path" variant="filled">
                        {{ __('Make new codes') }}
                    </flux:button>
                </flux:modal.trigger>
            @endif
        </div>

        <div
            x-show="showRecoveryCodes"
            x-transition
            id="recovery-codes-section"
            class="relative overflow-hidden"
            x-bind:aria-hidden="!showRecoveryCodes"
        >
            <div class="mt-3 space-y-3">
                @error('recoveryCodes')
                    <x-ui.notice variant="error">{{ $message }}</x-ui.notice>
                @enderror

                @if (filled($recoveryCodes))
                    <div
                        class="grid gap-1 p-4 font-mono text-sm rounded-lg bg-surface-muted"
                        role="list"
                        aria-label="{{ __('Recovery codes') }}"
                    >
                        @foreach($recoveryCodes as $code)
                            <div
                                role="listitem"
                                class="select-text"
                                wire:loading.class="opacity-50 animate-pulse"
                            >
                                {{ $code }}
                            </div>
                        @endforeach
                    </div>
                    <flux:text variant="subtle" class="text-xs">
                        {{ __('Each code works once. If you run low, make new codes above.') }}
                    </flux:text>
                @endif
            </div>
        </div>
    </div>

    <x-ui.confirm name="confirm-regenerate-recovery-codes" title="Make new recovery codes?" action="regenerateRecoveryCodes" confirmLabel="Make new codes" danger>
        <p>Your current recovery codes stop working at once, including any you have written down or printed. Save the new ones before leaving this page.</p>
    </x-ui.confirm>
</div>

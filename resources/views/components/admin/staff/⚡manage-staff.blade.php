<?php

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\StaffService;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Staff')] class extends Component
{
    use PasswordValidationRules;

    /** null: no form; 0: adding someone; otherwise the user being edited. */
    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $resettingId = null;

    public string $name = '';

    public string $email = '';

    public string $role = Staff::METER_AGENT;

    public string $password = '';

    public string $password_confirmation = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function add(): void
    {
        $this->resetForm();
        $this->editingId = 0;
    }

    public function edit(int $userId): void
    {
        $user = User::query()->findOrFail($userId);
        $this->resetForm();
        $this->editingId = $user->id;
        $this->fill(['name' => $user->name, 'email' => $user->email, 'role' => $user->role]);
    }

    public function startReset(int $userId): void
    {
        $this->resetForm();
        $this->resettingId = User::query()->findOrFail($userId)->id;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function save(StaffService $staff): void
    {
        $adding = $this->editingId === 0;
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'not_regex:/\.invalid$/i', Rule::unique(User::class)->ignore($adding ? null : $this->editingId)],
            'role' => ['required', Rule::in(array_keys(StaffService::ROLES))],
            ...($adding ? ['password' => $this->passwordRules()] : []),
        ]);

        $adding
            ? $staff->create(Auth::user(), $validated['name'], $validated['email'], $validated['role'], $validated['password'])
            : $staff->update(Auth::user(), User::query()->findOrFail($this->editingId), $validated['name'], $validated['email'], $validated['role']);

        $this->dispatch('toast', type: 'success', message: $adding ? $validated['name'].' can now sign in with that email and password.' : 'Staff details saved.');
        $this->resetForm();
    }

    public function resetPassword(StaffService $staff): void
    {
        $this->validate(['password' => $this->passwordRules()]);
        $user = User::query()->findOrFail($this->resettingId);
        $staff->resetPassword(Auth::user(), $user, $this->password);
        $this->dispatch('toast', type: 'success', message: 'Password reset. '.$user->name.' was signed out everywhere; give them the new password.');
        $this->resetForm();
    }

    public function setActive(int $userId, bool $active, StaffService $staff): void
    {
        $user = $staff->setActive(Auth::user(), User::query()->findOrFail($userId), $active);
        Flux::modal('deactivate-'.$userId)->close();
        $this->dispatch('toast', type: 'success', message: $active ? $user->name.' can sign in again.' : $user->name.' is deactivated and was signed out.');
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        return [
            'staff' => User::query()->where('is_system', false)->orderByDesc('active')->orderBy('role')->orderBy('name')->get(),
            'roles' => StaffService::ROLES,
            'me' => Auth::id(),
        ];
    }

    private function resetForm(): void
    {
        $this->reset('editingId', 'resettingId', 'name', 'email', 'role', 'password', 'password_confirmation');
        $this->resetValidation();
    }
};
?>

<div class="space-y-8">
    <x-ui.page-header title="Staff" description="Who can sign in. Administrators can do everything; meter agents can only record meter readings.">
        <x-slot:actions>
            <flux:button variant="primary" icon="plus" wire:click="add">Add staff member</flux:button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($editingId !== null || $resettingId !== null)
        <form wire:submit="{{ $resettingId !== null ? 'resetPassword' : 'save' }}" class="space-y-4 rounded-xl border p-5"
            {{-- It opens above the list: bring it into view and start typing there. --}}
            wire:key="staff-form-{{ $editingId ?? 'none' }}-{{ $resettingId ?? 'none' }}"
            x-init="$nextTick(() => { $el.scrollIntoView({ block: 'nearest' }); $el.querySelector('input')?.focus({ preventScroll: true }) })">
            @if ($resettingId !== null)
                <flux:heading level="2" size="lg">Reset password for {{ $staff->firstWhere('id', $resettingId)?->name }}</flux:heading>
                <flux:text>Give them this temporary password; they can change it under Settings → Security. They are signed out everywhere.</flux:text>
            @else
                <flux:heading level="2" size="lg">{{ $editingId === 0 ? 'Add a staff member' : 'Edit '.$staff->firstWhere('id', $editingId)?->name }}</flux:heading>
                <div class="grid gap-4 md:grid-cols-3">
                    <flux:input wire:model="name" label="Full name" required />
                    <flux:input wire:model="email" type="email" label="Email (used to sign in)" required />
                    <flux:select wire:model="role" label="Role">
                        @foreach ($roles as $value => $label)
                            <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            @endif
            @if ($editingId === 0 || $resettingId !== null)
                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input wire:model="password" type="password" label="{{ $resettingId !== null ? 'New password' : 'Password' }}" viewable required />
                    <flux:input wire:model="password_confirmation" type="password" label="Repeat password" viewable required />
                </div>
            @endif
            <div class="flex gap-2">
                <flux:button type="submit" variant="primary">{{ $resettingId !== null ? 'Reset password' : ($editingId === 0 ? 'Add staff member' : 'Save') }}</flux:button>
                <flux:button type="button" variant="ghost" wire:click="cancel">Cancel</flux:button>
            </div>
        </form>
    @endif

    @error('role')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror
    @error('active')<x-ui.notice variant="error">{{ $message }}</x-ui.notice>@enderror

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white">
        <table class="ba-table ba-table-stack w-full text-sm">
            <caption class="sr-only">Staff accounts</caption>
            <thead><tr><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Last sign-in</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                @foreach ($staff as $user)
                    <tr wire:key="staff-{{ $user->id }}" @class(['align-top', 'text-zinc-500' => ! $user->active])>
                        <td class="ba-stack-title">
                            <div class="font-medium">{{ $user->name }} @if ($user->id === $me)<span class="text-xs font-normal text-zinc-500">(you)</span>@endif</div>
                            <div class="text-xs text-zinc-500">{{ $user->email }}</div>
                        </td>
                        <td data-label="Role">{{ $roles[$user->role] ?? $user->role }}</td>
                        <td data-label="Status">
                            <flux:badge size="sm" :color="$user->active ? 'green' : 'zinc'">{{ $user->active ? 'Active' : 'Deactivated' }}</flux:badge>
                            @if ($user->two_factor_confirmed_at)<flux:badge size="sm" color="sky">2FA</flux:badge>@endif
                        </td>
                        <td data-label="Last sign-in" class="whitespace-nowrap">{{ $user->last_login_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') ?? 'Never' }}</td>
                        <td class="ba-table-actions">
                            <div class="flex flex-wrap justify-end gap-x-4 gap-y-2">
                                <button type="button" class="underline" wire:click="edit({{ $user->id }})">Edit</button>
                                <button type="button" class="underline" wire:click="startReset({{ $user->id }})">Reset password</button>
                                @if ($user->id !== $me)
                                    @if ($user->active)
                                        <flux:modal.trigger name="deactivate-{{ $user->id }}"><button type="button" class="text-red-700 underline">Deactivate</button></flux:modal.trigger>
                                        <x-ui.confirm name="deactivate-{{ $user->id }}" title="Deactivate {{ $user->name }}?" action="setActive({{ $user->id }}, false)" confirmLabel="Deactivate" danger>
                                            <p>They are signed out at once and cannot sign in again until reactivated. Everything they recorded is kept.</p>
                                        </x-ui.confirm>
                                    @else
                                        <button type="button" class="underline" wire:click="setActive({{ $user->id }}, true)">Reactivate</button>
                                    @endif
                                @endif
                                <a class="underline" href="{{ route('admin.activity.index', ['type' => 'User', 'record' => $user->id]) }}" wire:navigate>History</a>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

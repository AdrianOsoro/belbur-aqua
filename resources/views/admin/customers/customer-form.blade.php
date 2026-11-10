{{-- Part of the admin.customers.manage-customers Livewire component; shares its state. --}}
{{-- =====================================================
     Create / edit customer form
     ===================================================== --}}

@if ($showForm)

    <form
        wire:submit="saveCustomer"
        class="space-y-4 rounded-lg border p-5"
    >

        <flux:heading size="lg">

            {{
                $editingCustomerId
                    ? 'Edit Customer'
                    : 'Add Customer'
            }}

            </flux:heading>

            @if (! $editingCustomerId)
                <flux:text class="text-sm text-zinc-500">
                    Customer number will be generated automatically.
                </flux:text>
            @endif

            <flux:input
                wire:model="name"
                label="Customer Name"
            />

        @error('name')

            <div class="text-sm text-red-600">
                {{ $message }}
            </div>

        @enderror


        <flux:input
            wire:model="phone"
            label="Phone"
            placeholder="e.g. 0720550358"
        />

        @error('phone')

            <div class="text-sm text-red-600">
                {{ $message }}
            </div>

        @enderror


        <flux:select
            wire:model="status"
            label="Status"
        >

            <flux:select.option
                value="ACTIVE"
            >
                Active
            </flux:select.option>

            <flux:select.option
                value="INACTIVE"
            >
                Inactive
            </flux:select.option>

        </flux:select>


        @error('status')

            <div class="text-sm text-red-600">
                {{ $message }}
            </div>

        @enderror


        <div class="flex gap-3">

            <flux:button
                type="submit"
                variant="primary"
            >

                {{
                    $editingCustomerId
                        ? 'Save Changes'
                        : 'Create Customer'
                }}

            </flux:button>


            <flux:button
                type="button"
                variant="ghost"
                wire:click="cancelForm"
            >
                Cancel
            </flux:button>

        </div>

    </form>

@endif

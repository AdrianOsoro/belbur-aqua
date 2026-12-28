{{-- Add or edit a customer in a side panel. Used by any component with the EditsCustomers trait. --}}
<flux:modal wire:model.self="showForm" variant="flyout" class="w-full max-w-md" wire:close="cancelForm">
    <form wire:submit="saveCustomer" class="space-y-5">
        <div>
            <flux:heading level="2" size="lg">{{ $editingCustomerId ? 'Edit customer details' : 'Add customer' }}</flux:heading>
            <flux:text class="mt-1">
                {{ $editingCustomerId ? 'Connections, zones and addresses are changed under Connections and meters.' : 'A customer number is given automatically.' }}
            </flux:text>
        </div>

        <flux:input wire:model="name" label="Customer name" autocomplete="off" />
        <flux:input wire:model="phone" label="Phone" placeholder="e.g. 0720 550 358" inputmode="tel"
            description="Bills, receipts and reminders are texted to this number. Two numbers? Type both: texts go to each." />
        @error('confirmDuplicate')
            <x-ui.notice variant="warning">
                <p>{{ $message }}</p>
                <flux:checkbox class="mt-2" wire:model="confirmDuplicate" label="Add a new customer anyway" />
            </x-ui.notice>
        @enderror

        @unless ($editingCustomerId)
            @php($formZones = \App\Models\Zone::names())
            <fieldset class="space-y-3 rounded-lg border border-line p-3">
                <legend class="px-1 text-sm font-medium">Water connection</legend>
                <flux:text class="text-xs">Fill in now if the meter is installed, or leave empty and add it later on the customer's page.</flux:text>
                @if ($formZones !== [])
                    <flux:select wire:model="newConnection.zone" label="Zone" description="Add zones on Settings → Zones.">
                        <flux:select.option value="">No zone</flux:select.option>
                        @foreach ($formZones as $option)<flux:select.option :value="$option">{{ $option }}</flux:select.option>@endforeach
                    </flux:select>
                @else
                    <flux:input wire:model="newConnection.zone" label="Zone" placeholder="e.g. Zone A" />
                @endif
                <div class="grid items-start gap-3 sm:grid-cols-2">
                    <flux:input wire:model="newConnection.meterNumber" label="Meter number" placeholder="e.g. 25061608" autocomplete="off" />
                    <flux:input wire:model="newConnection.initialReading" label="First meter reading" type="number" min="0" step="0.0001"
                        placeholder="Number on the dial" description:trailing="0 only if the dial shows 0." />
                </div>
                <flux:input wire:model="newConnection.connectedAt" type="date" label="Connection date" />
                <flux:input wire:model="newConnection.address" label="Directions or landmark"
                    description="Shown to the meter reader, e.g. blue gate opposite the church." />
            </fieldset>
        @endunless

        <details class="rounded-lg border border-line p-3" @if ($details['id_number'] || $details['alt_phone'] || $details['email'] || $details['landlord_name']) open @endif>
            <summary class="cursor-pointer text-sm font-medium">More details (optional)</summary>
            <div class="mt-3 space-y-3">
                <flux:radio.group wire:model="details.kind" label="This customer is" variant="segmented">
                    <flux:radio value="PERSON" label="A person" />
                    <flux:radio value="BUSINESS" label="A business" />
                    <flux:radio value="INSTITUTION" label="An institution" />
                </flux:radio.group>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="details.id_number" label="ID or registration no." maxlength="30" />
                    <flux:input wire:model="details.kra_pin" label="KRA PIN" maxlength="20" />
                    <flux:input wire:model="details.alt_phone" label="Second phone" inputmode="tel" description="Gets the same texts as Phone." />
                    <flux:input wire:model="details.email" label="Email" type="email" />
                </div>
                <flux:text class="text-xs">If the customer rents: the property owner, to call about arrears or a change of tenant.</flux:text>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="details.landlord_name" label="Landlord" />
                    <flux:input wire:model="details.landlord_phone" label="Landlord phone" inputmode="tel" />
                </div>
            </div>
        </details>

        {{-- A new customer is active: the choice only matters when editing. --}}
        @if ($editingCustomerId)
            <flux:radio.group wire:model="status" label="Status" variant="segmented">
                <flux:radio value="ACTIVE" label="Active" />
                <flux:radio value="INACTIVE" label="Inactive" />
            </flux:radio.group>
        @endif

        <flux:checkbox wire:model="smsOptOut" label="Does not want announcements"
            description="Group messages skip this customer. Bills and receipts are still texted." />

        <div class="flex justify-end gap-2 pt-2">
            <flux:button type="button" variant="ghost" wire:click="cancelForm">Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editingCustomerId ? 'Save changes' : 'Create customer' }}</flux:button>
        </div>
    </form>
</flux:modal>

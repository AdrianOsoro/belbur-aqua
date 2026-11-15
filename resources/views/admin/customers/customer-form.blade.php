{{-- Add or edit a customer in a side panel. Used by any component with the EditsCustomers trait. --}}
<flux:modal wire:model.self="showForm" variant="flyout" class="w-full max-w-md" wire:close="cancelForm">
    <form wire:submit="saveCustomer" class="space-y-5">
        <div>
            <flux:heading level="2" size="lg">{{ $editingCustomerId ? 'Edit customer details' : 'Add customer' }}</flux:heading>
            <flux:text class="mt-1">
                {{ $editingCustomerId ? 'Connections, zones and addresses are changed under Connections and meters.' : 'A customer number is given automatically. Add their water connection and meter afterwards on their page.' }}
            </flux:text>
        </div>

        <flux:input wire:model="name" label="Customer name" autocomplete="off" />
        <flux:input wire:model="phone" label="Phone" placeholder="e.g. 0720 550 358" inputmode="tel"
            description="Bills, receipts and reminders are texted to this number." />
        @error('confirmDuplicate')
            <div class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                <p>{{ $message }}</p>
                <flux:checkbox wire:model="confirmDuplicate" label="Add a new customer anyway" />
            </div>
        @enderror

        <details class="rounded-lg border border-zinc-200 p-3" @if ($details['id_number'] || $details['alt_phone'] || $details['email'] || $details['landlord_name']) open @endif>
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
                    <flux:input wire:model="details.alt_phone" label="Second phone" inputmode="tel" />
                    <flux:input wire:model="details.email" label="Email" type="email" />
                </div>
                <flux:text class="text-xs">If the customer rents: the property owner, to call about arrears or a change of tenant.</flux:text>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="details.landlord_name" label="Landlord" />
                    <flux:input wire:model="details.landlord_phone" label="Landlord phone" inputmode="tel" />
                </div>
            </div>
        </details>

        <flux:radio.group wire:model="status" label="Status" variant="segmented">
            <flux:radio value="ACTIVE" label="Active" />
            <flux:radio value="INACTIVE" label="Inactive" />
        </flux:radio.group>

        <flux:checkbox wire:model="smsOptOut" label="Does not want announcements"
            description="Group messages skip this customer. Bills and receipts are still texted." />

        <div class="flex justify-end gap-2 pt-2">
            <flux:button type="button" variant="ghost" wire:click="cancelForm">Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editingCustomerId ? 'Save changes' : 'Create customer' }}</flux:button>
        </div>
    </form>
</flux:modal>

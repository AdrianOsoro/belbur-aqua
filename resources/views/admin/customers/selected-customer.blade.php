{{-- Part of the admin.customers.manage-customers Livewire component; shares its state. --}}
{{-- =====================================================
     Selected customer
     ===================================================== --}}

     @if (
        $selectedCustomer
        &&
        ! $showForm
    )

        <div
            id="customer-details"
            class="space-y-6 rounded-lg border p-5"
        >

        {{-- Customer heading --}}

        <div
            class="flex items-start
                   justify-between gap-4"
        >

            <div>

                <flux:heading size="lg">
                    {{ $selectedCustomer->name }}
                </flux:heading>

                <flux:text>
                    {{
                        $selectedCustomer
                            ->customer_number
                    }}
                </flux:text>

            </div>


            <div class="flex gap-2">

                <flux:button
                    size="sm"
                    wire:click="
                        editCustomer(
                            {{ $selectedCustomer->id }}
                        )
                    "
                >
                    Edit
                </flux:button>


                <flux:button
                    size="sm"
                    variant="ghost"
                    wire:click="closeCustomer"
                >
                    Close
                </flux:button>

            </div>

        </div>


        {{-- Customer information --}}

        <div
            class="grid gap-4 md:grid-cols-3"
        >

            <div>

                <div
                    class="text-sm text-zinc-500"
                >
                    Phone
                </div>

                <div>
                    {{
                        $selectedCustomer->phone
                            ?? '—'
                    }}
                </div>

            </div>


            <div>

                <div
                    class="text-sm text-zinc-500"
                >
                    Customer Status
                </div>

                <div>
                    {{
                        ucfirst(
                            strtolower(
                                $selectedCustomer
                                    ->status
                            )
                        )
                    }}
                </div>

            </div>


            <div>

                <div
                    class="text-sm text-zinc-500"
                >
                    Connections
                </div>

                <div>
                    {{
                        $selectedCustomer
                            ->connections_count
                    }}
                </div>

            </div>

        </div>


        {{-- =================================================
             Customer account status
             ================================================= --}}

        <div class="border-t pt-5">

            <flux:heading size="sm">
                Customer account status
            </flux:heading>


            @if (
                $selectedCustomer->status
                === 'ACTIVE'
            )

                <div
                    class="mt-3 rounded-xl border
                           border-red-200
                           bg-red-50 p-4"
                >

                    <div
                        class="flex items-start
                               justify-between gap-4"
                    >

                        <div>

                            <div
                                class="font-medium
                                       text-red-800"
                            >
                                Deactivate customer
                            </div>

                            <div
                                class="mt-1 text-sm
                                       text-red-700"
                            >
                                Deactivation removes
                                this customer from the
                                normal active customer
                                directory. Billing,
                                payment, connection and
                                meter history will be
                                preserved.
                            </div>

                        </div>


                        <flux:button
                            type="button"
                            wire:click="
                                requestDeactivateCustomer(
                                    {{ $selectedCustomer->id }}
                                )
                            "
                        >
                            Deactivate
                        </flux:button>

                    </div>


                    @if (
                        $showDeactivateConfirmation
                        &&
                        $deactivatingCustomerId
                            === $selectedCustomer->id
                    )

                        <div
                            class="mt-4 border-t
                                   border-red-200 pt-4"
                        >

                            <div
                                class="font-semibold
                                       text-red-900"
                            >
                                Deactivate
                                {{ $selectedCustomer->name }}?
                            </div>


                            <p
                                class="mt-2 text-sm
                                       text-red-800"
                            >
                                This customer will no
                                longer appear in the
                                default active customer
                                directory.
                            </p>


                            <p
                                class="mt-2 text-sm
                                       text-red-800"
                            >
                                Historical bills,
                                payments, connections,
                                meter records and other
                                account history will not
                                be deleted.
                            </p>


                            <div
                                class="mt-4 flex gap-2"
                            >

                                <flux:button
                                    type="button"
                                    variant="ghost"
                                    wire:click="
                                        cancelDeactivateCustomer
                                    "
                                >
                                    Cancel
                                </flux:button>


                                <flux:button
                                    type="button"
                                    wire:click="
                                        deactivateCustomer
                                    "
                                >
                                    Confirm Deactivation
                                </flux:button>

                            </div>

                        </div>

                    @endif

                </div>

            @else

                <div
                    class="mt-3 rounded-xl border
                           border-emerald-200
                           bg-emerald-50 p-4"
                >

                    <div
                        class="flex items-start
                               justify-between gap-4"
                    >

                        <div>

                            <div
                                class="font-medium
                                       text-emerald-800"
                            >
                                Inactive customer
                            </div>

                            <div
                                class="mt-1 text-sm
                                       text-emerald-700"
                            >
                                This customer is not
                                included in the normal
                                active directory. Their
                                historical records are
                                still preserved.
                            </div>

                        </div>


                        <flux:button
                            type="button"
                            wire:click="
                                reactivateCustomer(
                                    {{ $selectedCustomer->id }}
                                )
                            "
                        >
                            Reactivate
                        </flux:button>

                    </div>

                </div>

            @endif

        </div>


        {{-- =================================================
             Customer connections child component
             ================================================= --}}

        <div class="border-t pt-5">

            <livewire:admin.customers.customer-connections
                :customer-id="$selectedCustomer->id"
                :key="'customer-connections-'.$selectedCustomer->id"
            />

        </div>

    </div>

@endif

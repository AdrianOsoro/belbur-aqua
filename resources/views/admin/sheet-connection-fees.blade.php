{{-- Connection fees from the Google Sheet (SheetHistory::connectionFees), as the Sheet had them. --}}
<div class="mt-3 overflow-x-auto rounded-xl border border-zinc-200 bg-white">
    <table class="ba-table ba-table-stack w-full text-sm">
        <caption class="sr-only">Connection fees from before the app</caption>
        <thead><tr><th scope="col">Name</th><th scope="col" class="text-right">Fee</th><th scope="col" class="text-right">Paid</th><th scope="col">Status in the Sheet</th><th scope="col">Payments</th></tr></thead>
        <tbody>
            @foreach ($fees as $fee)
                <tr wire:key="sheet-fee-{{ $fee->id }}">
                    <td data-label="Name" class="font-medium text-zinc-900">@if ($fee->customer_id)<a href="{{ route('admin.billing.accounts.show', ['customer' => $fee->customer_id]) }}" wire:navigate class="hover:text-accent hover:underline">{{ $fee->name }}</a>@else{{ $fee->name }}@endif</td>
                    <td data-label="Fee" class="text-right"><x-ui.money :amount="(string) $fee->required" /></td>
                    <td data-label="Paid" class="ba-stack-key text-right font-medium"><x-ui.money :amount="(string) $fee->paid" /></td>
                    <td data-label="Status in the Sheet"><span class="block max-w-52 whitespace-normal">{{ $fee->status ?? '—' }}</span></td>
                    <td data-label="Payments">
                        <div class="max-w-72 space-y-1 whitespace-normal">
                            @forelse ($fee->payments as $payment)
                                <div>{{ $payment->paid_on !== null ? \Carbon\CarbonImmutable::parse($payment->paid_on)->format('j M Y') : 'No date' }} · <x-ui.money :amount="(string) $payment->amount" />@if ($payment->method) · {{ $payment->method }}@endif
                                    @if ($payment->notes)<span class="block text-xs text-zinc-500">{{ $payment->notes }}</span>@endif</div>
                            @empty
                                None listed
                            @endforelse
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

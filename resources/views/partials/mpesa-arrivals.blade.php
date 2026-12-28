@use('App\Mpesa\Paybills')
@use('Illuminate\Support\Str')
{{-- How M-Pesa payments arrive, what each Paybill received, and the statement upload (not while a statement is open). --}}
<div class="space-y-8" wire:key="mpesa-arrivals">
    <x-ui.notice variant="info">
        @if ($senders !== [])
            {{ implode(' and ', $senders) }} {{ count($senders) > 1 ? 'send' : 'sends' }} each payment here as it happens. {{ $autoRecord ? 'Payments that match a customer are recorded straight away.' : 'Matched payments wait under Needs attention for you to record.' }}
        @else
            Payments arrive by statement upload for now. Your system administrator can switch on automatic payments once KCB (or Safaricom, for a Paybill of your own) has approved them.
        @endif
    </x-ui.notice>

    @if ($paybills !== [])
        <section class="space-y-3" aria-labelledby="paybills-heading">
            <flux:heading level="2" id="paybills-heading" size="lg">Recorded by Paybill, last 30 days</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($paybills as $number => $got)
                    <x-ui.stat :label="'Paybill '.Paybills::label((string) $number)" :hint="number_format($got['payments']).' '.Str::plural('payment', $got['payments']).' from '.number_format($got['customers']).' '.Str::plural('customer', $got['customers'])"><x-ui.money :amount="$got['total']" /></x-ui.stat>
                @endforeach
            </div>
        </section>
    @endif

    @if (! $import)
        <form wire:submit="readStatement" class="space-y-3 rounded-xl border p-5">
            <flux:heading level="2" size="lg">Upload a Paybill statement</flux:heading>
            <flux:text>Download the statement from KCB or the M-Pesa portal and save it as <strong>CSV</strong> (in Excel: File → Save As → CSV). Payments are matched to customers and ones already recorded are skipped. Nothing is recorded until you confirm.</flux:text>
            <x-ui.paybill-choice />
            <flux:input type="file" wire:model="statement" accept=".csv,text/csv" label="Statement (CSV)" />
            <flux:button type="submit" variant="primary" icon="arrow-up-tray">Read statement</flux:button>
            <p wire:loading wire:target="statement,readStatement" class="text-sm text-zinc-500">Reading…</p>
        </form>
    @endif
</div>

<?php

use App\Mpesa\StatementReconciliation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * A statement held against what is recorded, both ways (StatementReconciliation). Reading a statement on the
 * M-Pesa page finds the money the statement shows; this also finds M-Pesa payments the statement never shows.
 * Reads only: nothing is recorded or changed here.
 */
new #[Title('Check a statement')] class extends Component
{
    use WithFileUploads;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $statement = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $secondStatement = null;

    /** Which Paybill the statement is for, asked only when customers are offered two. */
    public string $paybill = '';

    /** @var array<string, mixed>|null */
    public ?array $report = null;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function check(StatementReconciliation $reconciliation): void
    {
        $this->validate(['statement' => ['required', 'file', 'max:5120'], 'secondStatement' => ['nullable', 'file', 'max:5120']], ['statement.required' => 'Choose the statement (CSV) to check.']);
        $this->report = null; // (a refused statement left the last one's figures on screen)
        $this->report = $this->secondStatement
            ? $reconciliation->reconcilePair($this->statement, $this->secondStatement, Auth::user(), $this->paybill)
            : $reconciliation->reconcile($this->statement, Auth::user(), $this->paybill);
        $this->secondStatement = null;
        $this->statement = null;
    }
};
?>

<div class="space-y-6">
    <x-ui.page-header title="Check a statement" description="Hold a bank or M-Pesa statement against what is recorded, both ways: money the statement shows that was never recorded, and M-Pesa payments recorded that the statement never received. Nothing is changed here." />

    <form wire:submit="check" class="flex flex-wrap items-end gap-3 rounded-xl border border-zinc-200 bg-white p-4">
        <x-ui.paybill-choice />
        <flux:input type="file" wire:model="statement" label="Statement (CSV, as for M-Pesa payments)" accept=".csv,.txt" />
        <flux:input type="file" wire:model="secondStatement" :label="\App\Mpesa\Paybills::two() ? 'Second statement (optional, same Paybill)' : 'Second statement (optional)'" accept=".csv,.txt" />
        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="statement,secondStatement,check">Check it</flux:button>
        @error('secondStatement') <p class="w-full text-sm text-red-700">{{ $message }}</p> @enderror
        @error('statement') <p class="w-full text-sm text-red-700">{{ $message }}</p> @enderror
    </form>

    @if ($report)
        @php
            $ok = $report['not_on_statement'] === [] && $report['not_recorded'] === [] && $report['amounts_differ'] === [] && $report['reversed_but_recorded'] === [] && $report['without_code'] === [] && empty($report['review_receipts']);
        @endphp
        <section aria-labelledby="totals-heading" class="space-y-3">
            <h2 id="totals-heading" class="text-lg font-semibold">{{ \Carbon\Carbon::parse($report['from'])->format('j M Y') }} – {{ \Carbon\Carbon::parse($report['to'])->format('j M Y') }}</h2>
            @isset($report['ranges'])
                <p>Payments checked on the credit dates covered by each file:
                    @foreach ($report['ranges'] as [$from, $to])
                        {{ $from }} – {{ $to }}{{ $loop->last ? '.' : ', ' }}
                    @endforeach
                </p>
            @endisset
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.stat :label="isset($report['overlaps']) ? 'Received, counting shared receipts once (conflicting amounts excluded)' : 'Received, by the statement'" :hint="$report['statement_count'].' receipts'"><x-ui.money :amount="$report['statement_total']" /></x-ui.stat>
                <x-ui.stat label="Recorded as M-Pesa, those days" :hint="$report['recorded_count'].' payments'"><x-ui.money :amount="$report['recorded_total']" /></x-ui.stat>
            </div>
            @foreach ($report['other_paybills'] ?? [] as $other)
                <x-ui.notice variant="info">Left out: {{ number_format($other['count']) }} {{ Str::plural('payment', $other['count']) }} (<x-ui.money :amount="$other['total']" />) recorded on those days but paid to Paybill {{ $other['paybill'] }}. Check {{ $other['count'] === 1 ? 'it' : 'them' }} against that Paybill's statement.</x-ui.notice>
            @endforeach
            @if ($ok)
                <x-ui.notice>Everything matches: every receipt is recorded, and every M-Pesa payment recorded those days is on the statement{{ empty($report['other_paybills']) ? '' : ', apart from those left out above' }}.</x-ui.notice>
            @endif
        </section>

        @foreach (['review_receipts' => 'Receipts to check', 'overlaps' => 'Receipts counted once across both statements'] as $key => $heading)
            @if (!empty($report[$key]))
                <section class="space-y-2">
                    <h2 class="text-lg font-semibold">{{ $heading }}</h2>
                    @foreach ($report[$key] as $item)
                        <p><strong>{{ $item['receipt'] }}</strong>
                            @if ($item['different_amounts'] ?? false) Check the amounts. This receipt is excluded from the received total. @endif
                            @if ($item['repeated_in_file'] ?? false) This receipt appears more than once within a statement. Check the source rows. @endif
                            @if ($item['reversal'] ?? false) Check the reversal. The received total is before reversals. @endif
                            @foreach ($item['sources'] as $source)
                                <span class="block">Statement {{ $source['file'] }}, row {{ $source['row'] }} · {{ $source['kind'] === 'credit' ? 'money in' : 'reversal' }}
                                    @if ($source['amount'] !== null) <x-ui.money :amount="$source['amount']" /> @endif
                                </span>
                            @endforeach
                            @isset($item['recorded_payments'])
                                @forelse ($item['recorded_payments'] as $payment)
                                    <span class="block">Recorded payment
                                        <a class="underline" href="{{ route('admin.billing.accounts.show', $payment['customer_id']) }}" wire:navigate>{{ $payment['payment_number'] }}</a>
                                        · {{ $payment['paid_at'] }} · <x-ui.money :amount="$payment['amount']" />
                                    </span>
                                @empty
                                    <span class="block">No matching payment is recorded.</span>
                                @endforelse
                            @endisset
                        </p>
                    @endforeach
                </section>
            @endif
        @endforeach

        @foreach ([
            'not_on_statement' => ['Recorded, but not on the statement', 'These recorded payment codes do not appear on the uploaded statement. Open each payment and check the code against the customer\'s M-Pesa message.'],
            'not_recorded' => ['On the statement, not recorded', 'Money received with no payment recorded for it. Read the statement on the M-Pesa payments page to record it, or set it aside there if it is not a customer\'s.'],
            'amounts_differ' => ['Amounts differ', 'The payments recorded under the code add up to something else than the statement.'],
            'reversed_but_recorded' => ['Reversed by M-Pesa, still recorded', 'The statement shows a reversal for this code. Check the reversal and the recorded payment.'],
            'without_code' => ['M-Pesa payments without a code', 'Recorded as M-Pesa with no transaction code, so they cannot be checked against any statement. Add the code from the customer\'s message.'],
        ] as $key => [$heading, $explain])
            @if ($report[$key] !== [])
                <section aria-labelledby="{{ $key }}-heading" class="space-y-2">
                    <h2 id="{{ $key }}-heading" class="text-lg font-semibold">{{ $heading }} ({{ count($report[$key]) }})</h2>
                    <p class="text-sm text-zinc-600">{{ $explain }}@if ($key === 'not_on_statement' && \App\Mpesa\Paybills::two()) They may also have been paid to the other Paybill: read its statement on the M-Pesa payments page, then check this one again.@endif</p>
                    <ul class="divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm">
                        @foreach ($report[$key] as $item)
                            <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                                @if (isset($item['payment_id']))
                                    <a class="font-medium underline" href="{{ route('admin.billing.accounts.show', $item['customer_id']) }}" wire:navigate>{{ $item['payment_number'] }}</a>
                                    <span>{{ $item['reference'] ?? '' }} · {{ $item['paid_at'] }}</span>
                                    <span class="tabular-nums"><x-ui.money :amount="$item['amount']" /></span>
                                @elseif ($key === 'not_recorded')
                                    <span class="font-medium">{{ $item['receipt'] }}</span>
                                    <span>{{ $item['paid_at'] }}{{ $item['payer'] ? ' · '.$item['payer'] : '' }}{{ $item['account'] ? ' · account '.$item['account'] : '' }}</span>
                                    <span class="tabular-nums"><x-ui.money :amount="$item['amount']" /></span>
                                @else
                                    <span class="font-medium">{{ $item['receipt'] }}</span>
                                    <span>{{ count($item['payment_ids']) }} {{ Str::plural('payment', count($item['payment_ids'])) }} recorded</span>
                                    <span class="tabular-nums">@if (isset($item['statement']))statement <x-ui.money :amount="$item['statement']" />, @endif recorded <x-ui.money :amount="$item['recorded']" /></span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        @endforeach
    @endif
</div>

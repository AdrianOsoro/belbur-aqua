@extends('documents.layout')

@php
    use App\Queries\BillingDocuments;
    use App\Support\Decimal;
    $money = fn (string $amount): string => 'KES '.Decimal::format($amount);
@endphp

@section('title', 'Account statement')

@section('reference')
    <div class="num">{{ $customer->customer_number }}</div>
@endsection

@section('content')
    <div class="grid">
        <div>
            <div class="label">Customer</div>
            <div><strong>{{ $customer->name }}</strong></div>
            @if ($customer->phone)<div class="muted">{{ $customer->phone }}</div>@endif
        </div>
        <div>
            <div class="label">Account balance today</div>
            <div>
                @if (Decimal::compare($accountBalance, '0') > 0) <strong>{{ $money($accountBalance) }}</strong> owed
                @elseif (Decimal::compare($accountBalance, '0') < 0) <strong>{{ $money(ltrim($accountBalance, '-')) }}</strong> credit
                @else Settled
                @endif
            </div>
        </div>
    </div>

    <table>
        <thead>
            <tr><th>Date</th><th>Entry</th><th>Reference</th><th class="num">Charged</th><th class="num">Paid</th><th class="num">Balance</th></tr>
        </thead>
        <tbody>
            @forelse ($ledger as $entry)
                <tr>
                    <td style="white-space: nowrap">{{ \Illuminate\Support\Carbon::parse($entry['date'])->format('j M Y') }}</td>
                    <td>{{ BillingDocuments::ENTRY_LABELS[$entry['type']] ?? $entry['type'] }}@if ($entry['connection'])<div class="muted" style="font-size: 12px">{{ $entry['connection'] }}</div>@endif</td>
                    <td style="word-break: break-word">{{ $entry['reference'] ?? '—' }}</td>
                    <td class="num">{{ Decimal::compare($entry['debit'], '0') > 0 ? $money($entry['debit']) : '—' }}</td>
                    <td class="num">{{ Decimal::compare($entry['credit'], '0') > 0 ? $money($entry['credit']) : '—' }}</td>
                    <td class="num">{{ Decimal::compare($entry['balance'], '0') < 0 ? $money(ltrim($entry['balance'], '-')).' credit' : $money($entry['balance']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No account activity yet.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($ledger->hasPages())
        {{-- Only this page is printed: the page count stays on paper so a part is never taken for the whole
             statement, and the links (useless on paper) are left off the print. --}}
        <style>@media print { .statement-pages { display: none; } }</style>
        <p class="muted">Page {{ $ledger->currentPage() }} of {{ $ledger->lastPage() }} of this statement.
            <span class="statement-pages">
                @if ($ledger->previousPageUrl())<a href="{{ $ledger->previousPageUrl() }}">Previous page</a>@endif
                @if ($ledger->nextPageUrl())<a href="{{ $ledger->nextPageUrl() }}">Next page</a>@endif
                Print each page in turn for the full statement.
            </span>
        </p>
    @endif
@endsection

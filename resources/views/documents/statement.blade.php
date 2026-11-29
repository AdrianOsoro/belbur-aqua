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

    <table class="stack">
        <thead>
            <tr><th>Date</th><th>Entry</th><th>Reference</th><th class="num">Charged</th><th class="num">Paid</th><th class="num">Balance</th></tr>
        </thead>
        <tbody>
            @forelse ($ledger as $entry)
                <tr>
                    <td style="white-space: nowrap; font-weight: 600">{{ \Illuminate\Support\Carbon::parse($entry['date'])->format('j M Y') }}</td>
                    <td class="pair">{{ BillingDocuments::customerLabel($entry['type']) }}@if ($entry['connection'])<div class="muted" style="font-size: 12px">{{ $entry['connection'] }}</div>@endif</td>
                    <td class="wide" data-label="Reference" style="word-break: break-word">{{ BillingDocuments::customerReference($entry['reference'] ?? null) ?? '—' }}</td>
                    <td class="num" data-label="Charged">{{ Decimal::compare($entry['debit'], '0') > 0 ? $money($entry['debit']) : '—' }}</td>
                    <td class="num" data-label="Paid">{{ Decimal::compare($entry['credit'], '0') > 0 ? $money($entry['credit']) : '—' }}</td>
                    <td class="num" data-label="Balance">{{ Decimal::compare($entry['balance'], '0') < 0 ? $money(ltrim($entry['balance'], '-')).' credit' : $money($entry['balance']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted wide">No account activity yet.</td></tr>
            @endforelse
        </tbody>
    </table>

@endsection

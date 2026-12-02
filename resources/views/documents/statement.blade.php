@extends('documents.layout')

@php
    // The same words as the PDF (StatementsPdf): worked out once, in StatementPrintout.
    $p = \App\Support\StatementPrintout::of($customer, $ledger, $accountBalance);
@endphp

@section('title', 'Account statement')

@section('reference')
    <div class="num">{{ $customer->customer_number }}</div>
@endsection

@section('content')
    <div class="grid">
        <div>
            <div class="label">Customer</div>
            <div><strong>{{ $p['customer_name'] }}</strong></div>
            @if ($p['phone'])<div class="muted">{{ $p['phone'] }}</div>@endif
        </div>
        <div>
            <div class="label">Account balance today</div>
            <div>
                @if ($p['balance_word'] !== '') <strong>{{ $p['balance'] }}</strong> {{ $p['balance_word'] }} @else {{ $p['balance'] }} @endif
            </div>
        </div>
    </div>

    <table class="stack">
        <thead>
            <tr><th>Date</th><th>Entry</th><th>Reference</th><th class="num">Charged</th><th class="num">Paid</th><th class="num">Balance</th></tr>
        </thead>
        <tbody>
            @forelse ($p['entries'] as $entry)
                <tr>
                    <td style="white-space: nowrap; font-weight: 600">{{ $entry['date'] }}</td>
                    <td class="pair">{{ $entry['entry'] }}@if ($entry['connection'])<div class="muted" style="font-size: 12px">{{ $entry['connection'] }}</div>@endif</td>
                    <td class="wide" data-label="Reference" style="word-break: break-word">{{ $entry['reference'] ?? '—' }}</td>
                    <td class="num" data-label="Charged">{{ $entry['charged'] ?? '—' }}</td>
                    <td class="num" data-label="Paid">{{ $entry['paid'] ?? '—' }}</td>
                    <td class="num" data-label="Balance">{{ $entry['balance'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted wide">No account activity yet.</td></tr>
            @endforelse
        </tbody>
    </table>

@endsection

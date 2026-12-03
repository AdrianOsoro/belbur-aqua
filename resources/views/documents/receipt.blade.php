@extends('documents.layout')

@php
    $customer = $payment->customer;
    $money = fn (string $amount): string => 'KES '.\App\Support\Decimal::format($amount);
    // Anyone can check the receipt with this (App\Support\ReceiptSignature); none without a signing key.
    $qr = \App\Support\ReceiptSignature::qrSvg($payment);
@endphp

@section('title', 'Payment receipt')

@section('toolbar')
    @include('documents.partials.receipt-sizes')
@endsection

@section('reference')
    <div class="num">{{ $payment->payment_number }}</div>
@endsection

@section('content')
    @if ($payment->reversed_at)
        <div class="note" style="border:2px solid #b91c1c;color:#b91c1c;font-weight:600">
            REVERSED on {{ $payment->reversed_at->timezone(config('app.business_timezone'))->format('j M Y') }}: {{ $payment->reversal_reason }}.
            @if ($payment->transferredTo) Moved to {{ $payment->transferredTo->customer->customer_number }} as {{ $payment->transferredTo->payment_number }}. @endif
            This receipt is no longer valid.
        </div>
    @endif
    <div class="headline">
        <div class="primary"><div class="label">Amount received</div><div class="value">{{ $money((string) $payment->amount) }}</div></div>
        <div><div class="label">Date paid</div><div class="value">{{ $payment->paid_at->timezone(config('app.business_timezone'))->format('j M Y') }}</div></div>
        <div><div class="label">Receipt number</div><div class="value">{{ $payment->payment_number }}</div>@if ($payment->transaction_reference)<div class="muted">{{ \App\Models\Payment::methodLabel($payment->method) }} {{ $payment->transaction_reference }}</div>@endif</div>
    </div>
    <div class="grid">
        <div>
            <div class="label">Received from</div>
            <div><strong>{{ $customer->name }}</strong></div>
            <div class="muted">{{ $customer->customer_number }}@if ($payment->connection) · {{ $payment->connection->connection_number }}@endif</div>
        </div>
        <div>
            <div class="label">Date paid</div>
            <div>{{ $payment->paid_at->timezone(config('app.business_timezone'))->format('j M Y, H:i') }}</div>
            {{-- (A receipt recorded today out of a closed month: its real M-Pesa time is in the note, and belongs here.) --}}
            @if (preg_match('/M-Pesa time ([^:]+:\d{2}): .+ was closed/', (string) $payment->notes, $mpesaTime) === 1)
                <div class="muted" style="font-size: 12px">M-Pesa time: {{ $mpesaTime[1] }}</div>
            @endif
        </div>
        <div>
            <div class="label">Method</div>
            <div>{{ \App\Models\Payment::methodLabel($payment->method) }}@if ($payment->transaction_reference) · {{ $payment->transaction_reference }}@endif</div>
        </div>
        <div>
            <div class="label">Received by</div>
            <div>{{ $payment->recordedBy?->name ?? '—' }}</div>
        </div>
    </div>

    <table>
        <thead><tr><th>Applied to</th><th class="num">Amount</th></tr></thead>
        <tbody>
            @foreach ($lines as $line)
                <tr><td>{{ $line['label'] }}</td><td class="num">{{ $money($line['amount']) }}</td></tr>
            @endforeach
            @if (\App\Support\Decimal::compare($unallocated, '0') > 0)
                <tr><td>Held as account credit</td><td class="num">{{ $money($unallocated) }}</td></tr>
            @endif
            <tr class="total"><td>Amount received</td><td class="num">{{ $money((string) $payment->amount) }}</td></tr>
        </tbody>
    </table>

    <div class="note">
        <strong>Account balance today:</strong>
        @if (\App\Support\Decimal::compare($accountBalance, '0') > 0) {{ $money($accountBalance) }} owed
        @elseif (\App\Support\Decimal::compare($accountBalance, '0') < 0) {{ $money(ltrim($accountBalance, '-')) }} credit
        @else settled
        @endif
    </div>

    @if ($qr)
        <div class="receipt-check" style="display:flex;gap:14px;align-items:center;margin-top:18px">
            <div style="width:30mm;flex:none">{!! $qr !!}</div>
            <div class="muted" style="font-size:12px">
                <strong>Scan to check this receipt is genuine.</strong> The page that opens shows the receipt number, amount,
                date paid and customer number that {{ config('billing.business.name') }} signed. If they differ from this paper, it has been changed.
            </div>
        </div>
    @endif
@endsection

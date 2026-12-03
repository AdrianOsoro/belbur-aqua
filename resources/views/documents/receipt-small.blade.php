{{--
    A payment receipt for an 80 mm receipt printer (the usual thermal till printer): one narrow column, plain
    black text, no logo (thermal heads print a colour logo as a grey blur). Same figures as the A4 receipt.
--}}
@php
    $business = config('billing.business');
    $customer = $payment->customer;
    $money = fn (string $amount): string => 'KES '.\App\Support\Decimal::format($amount);
    $tz = config('app.business_timezone');
    // Anyone can check the receipt with this (App\Support\ReceiptSignature); none without a signing key.
    $qr = \App\Support\ReceiptSignature::qrSvg($payment);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt {{ $payment->payment_number }} · {{ $business['name'] }}</title>
    <style>
        :root { --ink: #000; --line: #cbd5e1; --accent: #0f766e; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f1f5f9; color: var(--ink); font: 13px/1.45 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        .toolbar { max-width: 560px; margin: 16px auto 0; display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; padding: 0 16px; }
        .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid var(--line); background: #fff; color: #0f172a; text-decoration: none; cursor: pointer; }
        .toolbar button { background: var(--accent); border-color: var(--accent); color: #fff; }
        .toolbar .sizes { display: inline-flex; margin-right: auto; }
        .toolbar .sizes a { border-radius: 0; }
        .toolbar .sizes a:first-child { border-radius: 6px 0 0 6px; }
        .toolbar .sizes a:last-child { border-radius: 0 6px 6px 0; margin-left: -1px; }
        .toolbar .sizes a[aria-current] { background: #e6f4f1; border-color: var(--accent); color: #115e59; font-weight: 600; position: relative; }
        .paper { width: 80mm; max-width: 100%; margin: 20px auto 32px; background: #fff; padding: 5mm 4mm 7mm; box-shadow: 0 1px 3px rgb(0 0 0 / .15); }
        .c { text-align: center; }
        .name { font-size: 15px; font-weight: 700; }
        .title { font-size: 14px; font-weight: 700; margin-top: 6px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 8px 0; }
        .row { display: flex; justify-content: space-between; gap: 8px; }
        .row > :last-child { text-align: right; font-variant-numeric: tabular-nums; }
        .total { font-size: 17px; font-weight: 700; }
        .void { border: 2px solid #000; padding: 4px 6px; font-weight: 700; margin-bottom: 8px; }
        .small { font-size: 11.5px; }
        @media print {
            @page { size: 80mm auto; margin: 0; }
            body { background: #fff; }
            .toolbar { display: none; }
            .paper { width: 72mm; margin: 0 auto; padding: 2mm 0 6mm; box-shadow: none; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        @include('documents.partials.receipt-sizes')
        <a href="{{ url()->previous() }}" onclick="if (window.opener) { window.close(); return false; }">Back</a>
        <button type="button" onclick="window.print()">Print</button>
    </div>
    <main class="paper">
        <div class="c">
            <div class="name">{{ $business['name'] }}</div>
            @foreach (['address', 'phone'] as $field)
                @if (filled($business[$field]))<div class="small">{{ $business[$field] }}</div>@endif
            @endforeach
            @if (filled($business['kra_pin'] ?? null))<div class="small">KRA PIN {{ $business['kra_pin'] }}</div>@endif
            <div class="title">Payment receipt</div>
        </div>
        <hr>
        @if ($payment->reversed_at)
            <div class="void">REVERSED {{ $payment->reversed_at->timezone($tz)->format('j M Y') }}: {{ $payment->reversal_reason }}. This receipt is no longer valid.</div>
        @endif
        <div class="row"><span>Receipt</span><span>{{ $payment->payment_number }}</span></div>
        <div class="row"><span>Date</span><span>{{ $payment->paid_at->timezone($tz)->format('j M Y H:i') }}</span></div>
        <div class="row"><span>Customer</span><span>{{ $customer->customer_number }}</span></div>
        <div>{{ $customer->name }}@if ($payment->connection)<span class="small"> · {{ $payment->connection->connection_number }}</span>@endif</div>
        <hr>
        <div class="row"><span>Paid by</span><span>{{ \App\Models\Payment::methodLabel($payment->method) }}</span></div>
        @if ($payment->transaction_reference)<div class="row"><span>Reference</span><span>{{ $payment->transaction_reference }}</span></div>@endif
        @foreach ($lines as $line)
            <div class="row small"><span>{{ $line['label'] }}</span><span>{{ $money($line['amount']) }}</span></div>
        @endforeach
        @if (\App\Support\Decimal::compare($unallocated, '0') > 0)
            <div class="row small"><span>Held as account credit</span><span>{{ $money($unallocated) }}</span></div>
        @endif
        <hr>
        <div class="row total"><span>Amount</span><span>{{ $money((string) $payment->amount) }}</span></div>
        <div class="row">
            <span>Balance now</span>
            <span>
                @if (\App\Support\Decimal::compare($accountBalance, '0') > 0) {{ $money($accountBalance) }} owed
                @elseif (\App\Support\Decimal::compare($accountBalance, '0') < 0) {{ $money(ltrim($accountBalance, '-')) }} credit
                @else Settled
                @endif
            </span>
        </div>
        <hr>
        <div class="row small"><span>Received by</span><span>{{ $payment->recordedBy?->name ?? '—' }}</span></div>
        @if ($qr)
            <hr>
            <div class="c">
                <div style="width:30mm;margin:0 auto">{!! $qr !!}</div>
                <div class="small">Scan to check this receipt is genuine</div>
            </div>
        @endif
        <div class="c small" style="margin-top: 8px">Printed {{ now($tz)->format('j M Y, H:i') }}<br>Thank you</div>
    </main>
</body>
</html>

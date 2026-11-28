{{-- The body of one water bill. Needs $bill, $paid, $outstanding and $accountBalance. --}}
@php
    $customer = $bill->connection->customer;
    $money = fn (string $amount): string => 'KES '.\App\Support\Decimal::format($amount);
    $pay = \App\Support\PaymentInstructions::text($customer);
    // The headline is everything owed, as the bill text's TOTAL DUE: with only this bill's amount there, a
    // customer with an imported balance read "KES 1,517.50" on paper and "TOTAL DUE KES 50,789.50" by text.
    $totalToPay = \App\Support\Decimal::compare($accountBalance, '0') > 0 ? $accountBalance : '0.00';
    $earlier = \App\Support\Decimal::subtract($totalToPay, $outstanding);
    $nothingToPay = \App\Support\Decimal::compare($totalToPay, '0') === 0;
@endphp
    <div class="headline">
        <div class="primary"><div class="label">Total to pay</div><div class="value">{{ $money($totalToPay) }}</div>
            @if ($nothingToPay)
                <div class="muted">{{ \App\Support\Decimal::compare($accountBalance, '0') < 0 ? 'Nothing to pay: covered by your credit' : 'Nothing to pay: paid in full' }}</div>
            @elseif (\App\Support\Decimal::compare($earlier, '0') > 0)
                <div class="muted">This bill {{ $money($outstanding) }} + earlier balance {{ $money($earlier) }}</div>
            @endif
        </div>
        <div><div class="label">Pay by</div><div class="value">{{ $nothingToPay ? 'Nothing to pay' : ($bill->due_date?->format('j M Y') ?? '—') }}</div></div>
        <div><div class="label">Customer number</div><div class="value">{{ $customer->customer_number }}</div><div class="muted">Bill {{ $bill->bill_number }}</div></div>
    </div>
    <div class="grid">
        <div>
            <div class="label">Customer</div>
            <div><strong>{{ $customer->name }}</strong></div>
            <div class="muted">{{ $customer->customer_number }}@if ($customer->phone) · {{ $customer->phone }}@endif</div>
        </div>
        <div>
            <div class="label">Connection</div>
            <div>{{ $bill->connection->connection_number }}@if ($bill->connection->zone) · {{ $bill->connection->zone }}@endif</div>
            {{-- An empty cell Excel saved as a number ("0", "0.0") is kept as imported, but not printed. --}}
            @if (\App\Models\Connection::usableAddress($bill->connection->address))<div class="muted">{{ $bill->connection->address }}</div>@endif
            <div class="muted">Meter {{ $bill->meterReading?->meterInstallation?->meter?->meter_number ?? '—' }}</div>
        </div>
        <div>
            <div class="label">Issued</div>
            <div>{{ $bill->created_at?->timezone(\App\Support\BusinessDate::timezone())->format('j M Y') ?? '—' }}</div>
        </div>
        <div>
            <div class="label">Due date</div>
            <div><strong>{{ $bill->due_date?->format('j M Y') ?? '—' }}</strong></div>
        </div>
    </div>

    <table>
        <thead><tr><th>Meter reading</th><th class="num">Value (m³)</th></tr></thead>
        <tbody>
            <tr><td>Previous reading</td><td class="num"><x-ui.meter-register size="sm" :value="(string) $bill->previous_reading" :align-with="(string) $bill->current_reading" /></td></tr>
            <tr><td>{{ $bill->meterReading?->is_estimated ? 'ESTIMATED reading' : 'Current reading' }}{{ $bill->meterReading?->reading_date ? ' ('.$bill->meterReading->reading_date->format('j M Y').')' : '' }}</td><td class="num"><x-ui.meter-register size="sm" :value="(string) $bill->current_reading" :align-with="(string) $bill->previous_reading" /></td></tr>
            <tr><td><strong>Water used</strong></td><td class="num"><strong>{{ \App\Support\Decimal::quantity((string) $bill->consumption) }}</strong></td></tr>
        </tbody>
    </table>

    <table>
        <thead><tr><th>Charges</th><th class="num">Amount</th></tr></thead>
        <tbody>
            <tr><td>Water: {{ \App\Support\Decimal::quantity((string) $bill->consumption) }} m³ × {{ $money((string) $bill->rate_per_m3) }}/m³</td><td class="num">{{ $money((string) $bill->consumption_charge) }}</td></tr>
            <tr><td>Standing fee{{ (int) $bill->months_covered > 1 ? ' ('.$bill->months_covered.' months: no reading for '.($bill->months_covered - 1).' '.\Illuminate\Support\Str::plural('month', $bill->months_covered - 1).')' : '' }}</td><td class="num">{{ $money((string) $bill->standing_fee) }}</td></tr>
            <tr class="total"><td>Bill total</td><td class="num">{{ $money((string) $bill->total_charges) }}</td></tr>
            <tr><td>Paid towards this bill</td><td class="num">{{ $money($paid) }}</td></tr>
            @if (\App\Support\Decimal::compare($creditCovers ?? '0', '0') > 0)
                <tr><td>Covered by credit on your account</td><td class="num">{{ $money($creditCovers) }}</td></tr>
            @endif
            <tr class="total"><td>Amount due on this bill</td><td class="num">{{ $money($outstanding) }}</td></tr>
        </tbody>
    </table>

    <div class="note">
        <div><strong>Account balance today:</strong>
            @if (\App\Support\Decimal::compare($accountBalance, '0') > 0) {{ $money($accountBalance) }} owed
            @elseif (\App\Support\Decimal::compare($accountBalance, '0') < 0) {{ $money(ltrim($accountBalance, '-')) }} credit
            @else settled
            @endif
        </div>
        <div class="muted">The account balance includes all bills, fees, adjustments and payments, not just this bill.</div>
        @if ($bill->meterReading?->is_estimated)
            <div style="margin-top: 8px"><strong>This bill is estimated</strong> because your meter could not be read ({{ $bill->meterReading->estimate_basis }}). Your next actual meter reading will correct it: you will only ever pay for the water you really used.</div>
        @endif
        @if ($pay !== '')
            <div style="margin-top: 8px">Pay by M-Pesa: Paybill <strong>{{ \App\Support\PaymentInstructions::paybill() }}</strong>, Account <strong>{{ \App\Support\PaymentInstructions::account($customer) }}</strong>. Your customer number is <strong>{{ $customer->customer_number }}</strong>.</div>
        @endif
    </div>

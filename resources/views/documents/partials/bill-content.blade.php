{{-- The body of one water bill. Needs $bill, $paid, $outstanding and $accountBalance. --}}
@php
    // Worked out once for this printout and the month's PDF (App\Support\BillPrintout), so they always agree.
    $p = \App\Support\BillPrintout::of(get_defined_vars());
@endphp
    <div class="headline">
        <div class="primary"><div class="label">Total to pay</div><div class="value">{{ $p['total_to_pay'] }}</div>
            @if ($p['total_note'] !== null)
                <div class="muted">{{ $p['total_note'] }}</div>
            @endif
        </div>
        <div><div class="label">Pay by</div><div class="value">{{ $p['pay_by'] }}</div></div>
        <div><div class="label">Customer number</div><div class="value">{{ $p['customer_number'] }}</div><div class="muted">Bill {{ $p['bill_number'] }}</div></div>
    </div>
    <div class="grid">
        <div>
            <div class="label">Customer</div>
            <div><strong>{{ $p['customer_name'] }}</strong></div>
            <div class="muted">{{ $p['customer_number'] }}@if ($p['phone']) · {{ $p['phone'] }}@endif</div>
        </div>
        <div>
            <div class="label">Connection</div>
            <div>{{ $p['connection_number'] }}@if ($p['zone']) · {{ $p['zone'] }}@endif</div>
            @if ($p['address'])<div class="muted">{{ $p['address'] }}</div>@endif
            <div class="muted">Meter {{ $p['meter_number'] }}</div>
        </div>
        <div>
            <div class="label">Issued</div>
            <div>{{ $p['issued'] }}</div>
        </div>
        <div>
            <div class="label">Due date</div>
            <div><strong>{{ $p['due_date'] }}</strong></div>
        </div>
    </div>

    <table>
        <thead><tr><th>Meter reading</th><th class="num">Value (m³)</th></tr></thead>
        <tbody>
            <tr><td>Previous reading</td><td class="num"><x-ui.meter-register size="sm" :value="(string) $bill->previous_reading" :align-with="(string) $bill->current_reading" /></td></tr>
            <tr><td>{{ $p['current_label'] }}</td><td class="num"><x-ui.meter-register size="sm" :value="(string) $bill->current_reading" :align-with="(string) $bill->previous_reading" /></td></tr>
            <tr><td><strong>Water used</strong></td><td class="num"><strong>{{ $p['water_used'] }}</strong></td></tr>
        </tbody>
    </table>

    <table>
        <thead><tr><th>Charges</th><th class="num">Amount</th></tr></thead>
        <tbody>
            <tr><td>{{ $p['water_line'] }}</td><td class="num">{{ $p['water_charge'] }}</td></tr>
            @foreach ($p['water_bands'] as $band)
                <tr><td style="padding-left: 1.5em" class="muted">{{ $band['line'] }}</td><td class="num muted">{{ $band['charge'] }}</td></tr>
            @endforeach
            <tr><td>{{ $p['standing_line'] }}</td><td class="num">{{ $p['standing_fee'] }}</td></tr>
            @if ($p['minimum_line'])
                <tr><td>{{ $p['minimum_line'] }}</td><td class="num">{{ $p['minimum_top_up'] }}</td></tr>
            @endif
            @foreach ($p['levies'] as $levy)
                <tr><td>{{ $levy['line'] }}</td><td class="num">{{ $levy['amount'] }}</td></tr>
            @endforeach
            <tr class="total"><td>Bill total</td><td class="num">{{ $p['bill_total'] }}</td></tr>
            <tr><td>Paid towards this bill</td><td class="num">{{ $p['paid'] }}</td></tr>
            @if ($p['credit_covers'] !== null)
                <tr><td>Covered by credit on your account</td><td class="num">{{ $p['credit_covers'] }}</td></tr>
            @endif
            <tr class="total"><td>Amount due on this bill</td><td class="num">{{ $p['amount_due'] }}</td></tr>
        </tbody>
    </table>

    <div class="note">
        <div><strong>Account balance today:</strong> {{ $p['balance'] }}</div>
        <div class="muted">The account balance includes all bills, fees, adjustments and payments, not just this bill.</div>
        @if ($p['estimated'])
            <div style="margin-top: 8px"><strong>This bill is estimated</strong> because your meter could not be read ({{ $p['estimate_basis'] }}). Your next actual meter reading will correct it: you will only ever pay for the water you really used.</div>
        @endif
        @if ($p['early_discount'] !== null)
            <div style="margin-top: 8px"><strong>{{ $p['early_discount'] }}</strong></div>
        @endif
        @if ($p['paybill'] !== null)
            <div style="margin-top: 8px">Pay by M-Pesa: Paybill <strong>{{ $p['paybill'] }}</strong>, Account <strong>{{ $p['account'] }}</strong>{{ $p['paybill_recommended'] ? ' (recommended)' : '' }}@if ($p['other_paybill'] !== null), or Paybill <strong>{{ $p['other_paybill'] }}</strong>, Account <strong>{{ $p['other_account'] }}</strong>@endif. Your customer number is <strong>{{ $p['customer_number'] }}</strong>.</div>
        @endif
    </div>

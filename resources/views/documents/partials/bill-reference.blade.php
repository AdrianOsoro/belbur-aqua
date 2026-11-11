{{-- Bill number and month for the letterhead. Needs $bill. --}}
    <div class="num">{{ $bill->bill_number }}</div>
    <div class="num muted">{{ $bill->billing_period->format('F Y') }}</div>
    @if ($bill->meterReading?->is_estimated)
        <div class="num"><strong>ESTIMATED BILL</strong></div>
    @endif

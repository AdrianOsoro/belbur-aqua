{{--
    A KES amount from a decimal string. With `balance`, positive reads "owed" in dark text
    (red is kept for things that need action now, such as overdue or destructive steps),
    negative reads "credit" in green and zero reads "Settled".
--}}
@props(['amount' => '0', 'balance' => false, 'currency' => 'KES'])

@php
    $value = \App\Support\Decimal::normalize(($amount === null || $amount === '') ? '0' : (string) $amount);
    $sign = \App\Support\Decimal::compare($value, '0');
@endphp

@if ($balance)
    <span {{ $attributes->class(['tabular-nums', 'font-semibold text-zinc-900' => $sign > 0, 'font-semibold text-green-700' => $sign < 0, 'text-zinc-500' => $sign === 0]) }}>
        @if ($sign === 0)
            Settled
        @else
            <span class="whitespace-nowrap">{{ $currency }} {{ \App\Support\Decimal::format(ltrim($value, '-')) }}</span> <span class="font-normal">{{ $sign > 0 ? 'owed' : 'credit' }}</span>
        @endif
    </span>
@else
    <span {{ $attributes->class('tabular-nums whitespace-nowrap') }}>{{ $currency }} {{ \App\Support\Decimal::format($value) }}</span>
@endif

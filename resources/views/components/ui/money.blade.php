{{--
    A KES amount from a decimal string. With `balance`, positive reads "owed" in dark text
    (red is kept for things that need action now, such as overdue or destructive steps),
    negative reads "credit" in green and zero reads "Settled". With `whole`, the amount is rounded to whole
    shillings (headline figures and sentences, where cents are noise).
    The eye button in the admin header hides amounts on screen: each amount carries an empty masked twin that
    CSS draws as "KES ••••••" (generated text, so copied text and the page's text keep only the real amount), and
    the body class ba-amounts-hidden (app.css) swaps one for the other without a reload.
    Confirmation dialogs always show the real amount. Printed documents never hide it.
--}}
@props(['amount' => '0', 'balance' => false, 'currency' => 'KES', 'whole' => false])

@php
    $value = \App\Support\Decimal::normalize(($amount === null || $amount === '') ? '0' : (string) $amount);
    $sign = \App\Support\Decimal::compare($value, '0');
    $places = $whole ? 0 : 2;
@endphp

@if ($balance)
    <span {{ $attributes->class(['tabular-nums', 'font-semibold text-zinc-900' => $sign > 0, 'font-semibold text-green-700' => $sign < 0, 'text-zinc-500' => $sign === 0]) }}>
        @if ($sign === 0)
            Settled
        @else
            <span data-money-value><span class="whitespace-nowrap">{{ $currency }} {{ \App\Support\Decimal::format(ltrim($value, '-'), $places) }}</span></span><span data-money-mask="{{ $currency }}" class="whitespace-nowrap"></span> <span class="font-normal">{{ $sign > 0 ? 'owed' : 'credit' }}</span>
        @endif
    </span>
@else
    <span {{ $attributes->class('tabular-nums whitespace-nowrap') }}><span data-money-value>{{ $currency }} {{ \App\Support\Decimal::format($value, $places) }}</span><span data-money-mask="{{ $currency }}"></span></span>
@endif

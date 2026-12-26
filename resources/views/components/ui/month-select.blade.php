@props(['selected' => null, 'label' => 'Month'])
{{-- A list of months, newest first. Not the browser's own month box: Firefox and Safari on a computer have no picker
     for it, only a text box that wants "2026-11" typed. The value is YYYY-MM; `selected` is the page's month, listed
     even when it is older than the two years shown. --}}
@php
    $newest = \App\Support\BusinessDate::today()->startOfMonth();
    $months = collect(range(0, 23))->map(fn (int $back) => $newest->subMonths($back)->format('Y-m'));
    if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', (string) $selected) === 1) {
        $months = $months->push($selected)->unique()->sortDesc();
    }
@endphp
<flux:select :label="$label" {{ $attributes->class('min-w-44') }}>
    @foreach ($months as $month)
        <option value="{{ $month }}" @selected($month === $selected)>{{ \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y') }}</option>
    @endforeach
</flux:select>

@props(['from' => null])
{{-- One line under a chart or table that reaches back to before the app: where those months' figures are from. --}}
@if ($from !== null && \App\Queries\SheetHistory::reaches(\Carbon\CarbonImmutable::parse($from)))
    <span {{ $attributes->class('block text-xs text-zinc-500') }}>Months before the app: from the Google Sheet.</span>
@endif

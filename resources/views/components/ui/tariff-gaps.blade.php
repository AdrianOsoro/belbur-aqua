{{-- Customer categories in use with no tariff for the month (App\Queries\TariffCoverage). --}}
@props(['gaps', 'month', 'link' => true])

@if ($gaps->isNotEmpty())
    @php
        $which = $gaps->map(fn ($gap) => number_format($gap['connections']).' '.strtolower($gap['label']).' '.\Illuminate\Support\Str::plural('connection', $gap['connections']))->join(', ');
        $sentence = $which.' cannot be billed until a tariff for '.($gaps->count() === 1 ? 'that category' : 'those categories').' is added';
    @endphp
    <x-ui.notice variant="error">
        <div><strong>No tariff for {{ $month->format('F Y') }}:</strong> {{ $sentence }}@if ($link) on <a class="underline" href="{{ route('admin.billing.tariffs') }}" wire:navigate>Tariffs</a>@endif.</div>
    </x-ui.notice>
@endif

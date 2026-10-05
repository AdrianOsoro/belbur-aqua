@if (auth()->user()?->role === 'ADMIN')
    <x-layouts::app :title="__('Overview')">
        @include('partials.aqua-admin-overview')
    </x-layouts::app>
@else
    @include('partials.legacy-dashboard')
@endif

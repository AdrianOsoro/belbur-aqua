@if (auth()->user()?->role === 'ADMIN')
    @include('partials.aqua-admin-shell')
@else
    @include('partials.agent-sidebar')
@endif

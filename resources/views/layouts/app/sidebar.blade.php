@if (auth()->user()?->role === 'ADMIN')
    @include('partials.aqua-admin-shell')
@else
    @include('partials.legacy-app-sidebar')
@endif

@can('manage')
    @include('partials.aqua-admin-shell')
@else
    @include('partials.agent-sidebar')
@endcan

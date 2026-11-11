{{-- One wording and colour for every status in the app. --}}
@props(['status'])

@php
    [$label, $color] = match (strtoupper((string) $status)) {
        'ACTIVE' => ['Active', 'green'],
        'INACTIVE' => ['Inactive', 'zinc'],
        'DISCONNECTED' => ['Disconnected', 'red'],
        'PENDING' => ['Pending', 'amber'],
        'CLOSED' => ['Closed', 'zinc'],
        'PAID' => ['Paid', 'green'],
        'PARTIALLY_PAID', 'PARTIALLY PAID' => ['Partly paid', 'blue'],
        'UNPAID' => ['Unpaid', 'zinc'],
        'OVERDUE' => ['Overdue', 'amber'],
        'VOID' => ['Void', 'zinc'],
        'OPEN' => ['Open', 'blue'],
        'APPROVED' => ['Approved', 'blue'],
        'CONFIRMED' => ['Confirmed', 'green'],
        'UNALLOCATED' => ['No fee yet', 'zinc'],
        default => [ucfirst(strtolower(str_replace('_', ' ', (string) $status))), 'zinc'],
    };
@endphp

<flux:badge size="sm" :color="$color" {{ $attributes }}>{{ $label }}</flux:badge>

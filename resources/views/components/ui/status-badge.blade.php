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
        // Text messages (App\Models\SmsMessage::STATUSES).
        'HELD' => ['Waiting for approval', 'sky'],
        'QUEUED' => ['Waiting', 'amber'],
        'SENDING' => ['Sending', 'amber'],
        'SENT' => ['Sent', 'green'],
        'DELIVERED' => ['Delivered', 'green'],
        'UNCONFIRMED' => ['Not confirmed', 'orange'],
        'PAUSED' => ['Paused', 'amber'],
        'LOGGED' => ['Logged', 'amber'],
        'FAILED' => ['Failed', 'red'],
        'SKIPPED' => ['Skipped', 'zinc'],
        // Jobs (App\Models\WorkOrder::STATUSES).
        'IN_PROGRESS' => ['In progress', 'blue'],
        'DONE' => ['Done', 'green'],
        'CANCELLED' => ['Cancelled', 'zinc'],
        // Meters (App\Models\Meter::STATUSES).
        'AVAILABLE' => ['In stock', 'blue'],
        'INSTALLED' => ['Installed', 'green'],
        'FAULTY' => ['Faulty', 'red'],
        'LOST' => ['Lost or stolen', 'red'],
        'RETIRED' => ['Retired', 'zinc'],
        default => [ucfirst(strtolower(str_replace('_', ' ', (string) $status))), 'zinc'],
    };
@endphp

<flux:badge size="sm" :color="$color" {{ $attributes }}>{{ $label }}</flux:badge>

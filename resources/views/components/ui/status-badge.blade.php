{{-- One wording and colour for every status in the app. Text, job and meter labels come from their models. --}}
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
        'HELD' => [\App\Models\SmsMessage::STATUSES['HELD'], 'sky'],
        'QUEUED' => [\App\Models\SmsMessage::STATUSES['QUEUED'], 'amber'],
        'SENDING' => [\App\Models\SmsMessage::STATUSES['SENDING'], 'amber'],
        'SENT' => [\App\Models\SmsMessage::STATUSES['SENT'], 'green'],
        'DELIVERED' => [\App\Models\SmsMessage::STATUSES['DELIVERED'], 'green'],
        'UNCONFIRMED' => [\App\Models\SmsMessage::STATUSES['UNCONFIRMED'], 'orange'],
        'PAUSED' => [\App\Models\SmsMessage::STATUSES['PAUSED'], 'amber'],
        'LOGGED' => [\App\Models\SmsMessage::STATUSES['LOGGED'], 'amber'],
        'FAILED' => [\App\Models\SmsMessage::STATUSES['FAILED'], 'red'],
        'SKIPPED' => [\App\Models\SmsMessage::STATUSES['SKIPPED'], 'zinc'],
        // Jobs (App\Models\WorkOrder::STATUSES).
        'IN_PROGRESS' => [\App\Models\WorkOrder::STATUSES['IN_PROGRESS'], 'blue'],
        'DONE' => [\App\Models\WorkOrder::STATUSES['DONE'], 'green'],
        'REJECTED' => ['Refused', 'red'],
        'CANCELLED' => [\App\Models\WorkOrder::STATUSES['CANCELLED'], 'zinc'],
        // Meters (App\Models\Meter::STATUSES).
        'AVAILABLE' => [\App\Models\Meter::STATUSES['AVAILABLE'], 'blue'],
        'INSTALLED' => [\App\Models\Meter::STATUSES['INSTALLED'], 'green'],
        'FAULTY' => [\App\Models\Meter::STATUSES['FAULTY'], 'red'],
        'LOST' => [\App\Models\Meter::STATUSES['LOST'], 'red'],
        'RETIRED' => [\App\Models\Meter::STATUSES['RETIRED'], 'zinc'],
        default => [ucfirst(strtolower(str_replace('_', ' ', (string) $status))), 'zinc'],
    };
@endphp

<flux:badge size="sm" :color="$color" {{ $attributes }}>{{ $label }}</flux:badge>

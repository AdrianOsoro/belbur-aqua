<?php

use App\Models\Activity;
use App\Models\Connection;
use App\Models\MeterInstallation;
use App\Models\ServiceFee;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Locked]
    public int $customerId;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    /** What each logged field is called on screen. Fields not listed here (ids, who recorded it) are not shown. */
    private const LABELS = [
        'customer_number' => 'Customer number', 'name' => 'Name', 'phone' => 'Phone', 'status' => 'Status',
        'legacy_customer_id' => 'Spreadsheet CustomerID', 'sms_opt_out' => 'Announcements', 'kind' => 'Customer type',
        'id_number' => 'ID or registration no.', 'kra_pin' => 'KRA PIN', 'alt_phone' => 'Second phone', 'email' => 'Email',
        'landlord_name' => 'Landlord', 'landlord_phone' => 'Landlord phone',
        'connection_number' => 'Connection number', 'zone' => 'Zone', 'address' => 'Premises / address',
        'connected_at' => 'Connected on', 'tariff_category' => 'Tariff',
        'installed_at' => 'Installed on', 'initial_reading' => 'Initial reading', 'removed_at' => 'Removed on',
        'final_reading' => 'Final reading', 'removal_reason' => 'Reason removed',
        'standard_fee' => 'Standard fee', 'piping_fee' => 'Piping fee', 'assessed_at' => 'Assessed on', 'notes' => 'Notes',
    ];

    private const MONEY = ['standard_fee', 'piping_fee'];

    private const DATES = ['connected_at', 'installed_at', 'removed_at', 'assessed_at'];

    private const READINGS = ['initial_reading', 'final_reading'];

    /**
     * An entry's changes as lines a person can read: the field's name, and the old and new values formatted for it.
     * Money comes back raw (the view shows it with x-ui.money); everything else as display text.
     *
     * @return list<array{label: string, money: bool, before: ?string, after: ?string}>
     */
    public function changeLines(Activity $entry): array
    {
        $lines = [];
        foreach ($entry->changes ?? [] as $field => [$before, $after]) {
            if (! isset(self::LABELS[$field])) {
                continue;
            }
            $money = in_array($field, self::MONEY, true);
            $lines[] = [
                'label' => self::LABELS[$field],
                'money' => $money,
                'before' => $money ? $this->raw($before) : $this->display($field, $before),
                'after' => $money ? $this->raw($after) : $this->display($field, $after),
            ];
        }

        return $lines;
    }

    private function raw(mixed $value): ?string
    {
        return $value === null || $value === '' || ! is_scalar($value) ? null : (string) $value;
    }

    private function display(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (! is_scalar($value)) {
            return '(changed)';
        }
        $text = (string) $value;

        return match (true) {
            in_array($field, self::DATES, true) => (string) rescue(fn () => \Carbon\CarbonImmutable::parse($text)->format('j M Y'), $text, false),
            in_array($field, self::READINGS, true) => is_numeric($text) ? \App\Support\Decimal::quantity($text) : $text,
            $field === 'sms_opt_out' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Not sent' : 'Sent',
            $field === 'tariff_category' => \App\Models\TariffSchedule::CATEGORIES[$text] ?? $text,
            $field === 'kind' => ['PERSON' => 'A person', 'BUSINESS' => 'A business', 'INSTITUTION' => 'An institution'][$text] ?? $text,
            $field === 'status' => ucfirst(strtolower(str_replace('_', ' ', $text))),
            default => $text,
        };
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $connections = Connection::query()->where('customer_id', $this->customerId)->pluck('id');
        $subjects = [
            'Customer' => [$this->customerId],
            'Connection' => $connections->all(),
            'MeterInstallation' => MeterInstallation::query()->whereIn('connection_id', $connections)->pluck('id')->all(),
            'ServiceFee' => ServiceFee::query()->whereIn('connection_id', $connections)->pluck('id')->all(),
        ];
        $entries = Activity::query()->with('actor:id,name')->where(function ($query) use ($subjects) {
            foreach ($subjects as $type => $ids) {
                if ($ids !== []) {
                    $query->orWhere(fn ($q) => $q->where('subject_type', $type)->whereIn('subject_id', array_map('strval', $ids)));
                }
            }
        })->latest('id')->paginate(20, pageName: 'historyPage');

        return ['entries' => $entries];
    }
};
?>

<section class="space-y-3" aria-labelledby="customer-history-heading">
    <flux:heading level="2" id="customer-history-heading" size="lg">Changes to this customer</flux:heading>
    <flux:text>Who changed the customer's details, connections, meters and new-service fees. Bills, payments and corrections have their own history on the other tabs.</flux:text>
    @php($subjects = ['Customer' => 'Customer', 'Connection' => 'Connection', 'MeterInstallation' => 'Meter', 'ServiceFee' => 'New-service fee'])
    @if ($entries->isEmpty())
        <x-ui.empty title="No changes recorded yet">Edits to the customer's details, connections, meters and fees appear here.</x-ui.empty>
    @else
    <ul class="divide-y divide-line rounded-xl border border-line bg-white">
        @foreach ($entries as $entry)
            <li class="space-y-1 p-4 text-sm" wire:key="history-{{ $entry->id }}">
                <div class="text-xs text-zinc-500">{{ $entry->created_at->timezone(\App\Support\BusinessDate::timezone())->format('j M Y H:i') }} · {{ $entry->actor?->name ?? 'System' }}</div>
                <div><span class="font-medium">{{ $subjects[$entry->subject_type] ?? \Illuminate\Support\Str::headline($entry->subject_type) }}</span> {{ $entry->subject_label }} · {{ $entry->description ?? strtolower(\Illuminate\Support\Str::headline($entry->action)) }}</div>
                @if ($entry->changes && $entry->action === 'updated' && ($lines = $this->changeLines($entry)) !== [])
                    <ul class="space-y-0.5 text-xs text-zinc-600">
                        @foreach ($lines as $line)
                            <li>
                                <span class="font-medium text-zinc-700">{{ $line['label'] }}:</span>
                                @if ($line['money'])
                                    @if ($line['before'] !== null)<x-ui.money :amount="$line['before']" />@else — @endif
                                    →
                                    @if ($line['after'] !== null)<x-ui.money :amount="$line['after']" />@else — @endif
                                @else
                                    {{ $line['before'] }} → {{ $line['after'] }}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </li>
        @endforeach
    </ul>
    @endif
    {{ $entries->links() }}
</section>

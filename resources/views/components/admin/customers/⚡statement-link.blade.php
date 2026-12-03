<?php

use App\Models\Customer;
use App\Models\StatementLink;
use App\Models\StatementLinkView;
use App\Services\StatementLinks;
use App\Support\BusinessDate;
use App\Support\Staff;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The customer's own statement link (StatementLinks): copy it to send by WhatsApp, make a new one (the old one stops
 * working, e.g. when a phone number changed hands), turn it off, and see when it was last opened.
 */
new class extends Component
{
    #[Locked]
    public int $customerId;

    public function boot(): void
    {
        abort_unless(Gate::allows('manage'), 403);
    }

    public function askReplace(): void
    {
        Flux::modal('confirm-replace-statement-link-'.$this->customerId)->show();
    }

    public function replace(StatementLinks $links): void
    {
        $actor = Staff::admin(Auth::user());
        $links->replace($this->customer(), $actor);
        Flux::modal('confirm-replace-statement-link-'.$this->customerId)->close();
        $this->dispatch('toast', message: 'New statement link made. The old one no longer works.', type: 'success');
    }

    public function askTurnOff(): void
    {
        Flux::modal('confirm-turn-off-statement-link-'.$this->customerId)->show();
    }

    public function turnOff(StatementLinks $links): void
    {
        $actor = Staff::admin(Auth::user());
        $links->turnOff($this->customer(), $actor);
        Flux::modal('confirm-turn-off-statement-link-'.$this->customerId)->close();
        $this->dispatch('toast', message: 'Statement link turned off.', type: 'success');
    }

    private function customer(): Customer
    {
        return Customer::query()->findOrFail($this->customerId);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $latest = StatementLink::query()->with('creator:id,name')->where('customer_id', $this->customerId)->latest('id')->first();
        $active = $latest?->revoked_at === null ? $latest : null;
        // Made for a number the customer no longer has (changed by an import, which fires no model event): it no
        // longer opens (StatementLinks::find), so it is not offered for copying.
        $phoneChanged = $active !== null && ! StatementLinks::phoneMatches($active, $this->customer());
        if ($phoneChanged) {
            $active = null;
        }

        return [
            'link' => $active,
            'url' => $active !== null ? StatementLinks::url($active->token) : null,
            'stopped' => $active === null && ! $phoneChanged ? $latest : null,
            'phoneChanged' => $phoneChanged,
            // Different addresses that opened it lately: one or two is the customer; many may mean it was passed around.
            'places' => $active !== null ? StatementLinkView::query()->where('statement_link_id', $active->id)
                ->where('viewed_at', '>=', BusinessDate::instant(now()->subDays(30)))->distinct()->count('ip_hash') : 0,
            'enabled' => StatementLinks::enabled(),
            'tz' => BusinessDate::timezone(),
        ];
    }
};
?>

<section class="ba-card space-y-3 p-4" aria-labelledby="statement-link-heading">
    <div class="flex items-center justify-between gap-2">
        <h3 id="statement-link-heading" class="text-sm font-semibold text-zinc-900">Statement link</h3>
        <span class="text-xs text-zinc-500">{{ $enabled ? 'In bill texts' : 'Not in texts (Settings)' }}</span>
    </div>

    @if ($link)
        <div class="flex items-center gap-2" x-data="{ copied: false }">
            <code class="min-w-0 flex-1 truncate rounded bg-surface-subtle px-2 py-1 text-xs" title="{{ $url }}">{{ $url }}</code>
            <button type="button" class="ba-tap text-xs font-medium text-accent underline"
                x-on:click="navigator.clipboard?.writeText(@js($url)); copied = true; setTimeout(() => copied = false, 1500)"
                x-text="copied ? 'Copied' : 'Copy'">Copy</button>
        </div>
        <p class="text-xs text-zinc-600">
            Made {{ $link->created_at->setTimezone($tz)->format('j M Y') }} {{ $link->creator ? 'by '.$link->creator->name : 'for a text' }}.
            @if ($link->last_opened_at)
                Opened {{ $link->opens }} {{ Str::plural('time', $link->opens) }}, last {{ $link->last_opened_at->setTimezone($tz)->format('j M Y, H:i') }}{{ $places > 1 ? ', from '.$places.' different places in the last 30 days' : '' }}.
            @else
                Not opened yet.
            @endif
        </p>
        <p class="text-xs text-zinc-500">Anyone with this link can see this customer's balance, bills and payments, without the phone number.</p>
    @else
        <p class="text-sm text-zinc-600">
            @if ($phoneChanged)
                The phone number changed: make a new link. The old link no longer opens.
                @if ($enabled) The next bill text brings a new one. @endif
            @elseif ($stopped)
                No working link: {{ StatementLink::REVOKED_REASONS[$stopped->revoked_reason] ?? 'stopped' }} on {{ $stopped->revoked_at->setTimezone($tz)->format('j M Y') }}.
                @if ($stopped->revoked_reason !== 'turned_off' && $enabled) The next bill text brings a new one. @endif
            @else
                No link yet. @if ($enabled) The next bill text brings one. @endif
            @endif
        </p>
    @endif

    <div class="flex flex-wrap gap-3">
        <button type="button" class="ba-tap text-xs font-medium text-accent hover:underline" wire:click="askReplace">{{ $link || $phoneChanged ? 'Make a new link' : 'Make a link' }}</button>
        @if ($link)
            <button type="button" class="ba-tap text-xs font-medium text-red-700 hover:text-red-900" wire:click="askTurnOff">Turn off</button>
        @endif
    </div>

    <x-ui.confirm :name="'confirm-replace-statement-link-'.$customerId" :title="$link ? 'Make a new statement link?' : 'Make a statement link?'" action="replace" :confirmLabel="$link ? 'Make a new link' : 'Make a link'">
        @if ($link)
            <p>The current link stops working at once, for anyone who has it (for example a previous owner of the phone). Texts from now on carry the new link.</p>
        @else
            <p>The customer can open their balance, bills and payments with it, without logging in. Anyone they forward it to can too.</p>
        @endif
    </x-ui.confirm>
    <x-ui.confirm :name="'confirm-turn-off-statement-link-'.$customerId" title="Turn off the statement link?" action="turnOff" confirmLabel="Turn off" danger>
        <p>The link stops working at once, and texts no longer carry one, until someone makes a new link here.</p>
    </x-ui.confirm>
</section>

{{-- Which Paybill a statement is for: asked only while customers are offered two (App\Mpesa\Paybills). No default, so the
     wrong one is not sent by habit. Bound to the page's $paybill. --}}
@if (\App\Mpesa\Paybills::two())
    <flux:select wire:model="paybill" label="Which Paybill is this statement for?">
        <flux:select.option value="">Choose the Paybill</flux:select.option>
        @foreach (\App\Mpesa\Paybills::all() as $number)
            <flux:select.option value="{{ $number }}">{{ \App\Mpesa\Paybills::label($number) }}</flux:select.option>
        @endforeach
    </flux:select>
@else
    @error('paybill') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
@endif

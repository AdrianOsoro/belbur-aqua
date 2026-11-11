{{-- Business letterhead for one printed page. Needs $title and $reference (trusted HTML). --}}
@php($business = config('billing.business'))
        <header>
            <div>
                <h1><img class="logo" src="{{ asset('images/brand/logo.png') }}" alt="{{ $business['name'] }}"></h1>
                @if (filled($business['slogan'] ?? null))<div class="muted"><em>{{ $business['slogan'] }}</em></div>@endif
                @foreach (['address', 'phone', 'email'] as $field)
                    @if (filled($business[$field]))<div class="muted">{{ $business[$field] }}</div>@endif
                @endforeach
                @if (filled($business['kra_pin'] ?? null))<div class="muted">KRA PIN {{ $business['kra_pin'] }}</div>@endif
            </div>
            <div>
                <h2>{{ $title }}</h2>
                {!! $reference !!}
            </div>
        </header>

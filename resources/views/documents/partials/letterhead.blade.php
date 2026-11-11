{{-- Business letterhead for one printed page. Needs $title and $reference (trusted HTML). --}}
@php($business = config('billing.business'))
        <header>
            <div>
                <h1><img class="logo" src="{{ asset('images/brand/logo.png') }}" alt="{{ $business['name'] }}"></h1>
                @foreach (['address', 'phone', 'email'] as $field)
                    @if (filled($business[$field]))<div class="muted">{{ $business[$field] }}</div>@endif
                @endforeach
            </div>
            <div>
                <h2>{{ $title }}</h2>
                {!! $reference !!}
            </div>
        </header>

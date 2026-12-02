{{-- A month's bills in one document, one bill per printed page, for printing or saving as one PDF. --}}
@php($title = 'Water bills · '.$month->format('F Y').($zone !== null ? ' · '.$zone : ''))
<!DOCTYPE html>
<html lang="en">
<head>
    @include('documents.partials.head', ['title' => $title])
</head>
<body>
    <div class="toolbar">
        {{-- Documents open in a new tab from the app: closing it returns there; opened directly, it goes back. --}}
        <a href="{{ url()->previous() }}" onclick="if (window.opener) { window.close(); return false; }">Back</a>
        <span style="margin-right:auto;padding:8px 0">{{ number_format(count($documents)) }} {{ \Illuminate\Support\Str::plural('bill', count($documents)) }}@if ($parts > 1) · part {{ $part }} of {{ $parts }}@endif</span>
        @if ($parts > 1)
            {{-- One part at a time: a whole month in one page was too much for a phone or an old computer to print. --}}
            @for ($p = 1; $p <= $parts; $p++)
                @if ($p === $part)<strong style="padding:8px 4px">Part {{ $p }}</strong>
                @else<a href="{{ route('admin.billing.run.bills.print', ['month' => $month->format('Y-m'), 'part' => $p] + ($zone !== null ? ['zone' => $zone] : [])) }}">Part {{ $p }}</a>@endif
            @endfor
        @endif
        @if (app(\App\Services\BillsPdf::class)->installed())
            {{-- Every bill of the month in one file, made on the server: no parts, any computer can print it. --}}
            <a href="{{ route('admin.billing.run.bills.pdf', ['month' => $month->format('Y-m')] + ($zone !== null ? ['zone' => $zone] : [])) }}">Download all as one PDF</a>
        @endif
        <button type="button" onclick="window.print()">{{ $parts > 1 ? 'Print this part / Save as PDF' : 'Print all / Save as PDF' }}</button>
    </div>
    @forelse ($documents as $document)
        <main class="page">
            @include('documents.partials.letterhead', ['title' => 'Water bill', 'reference' => view('documents.partials.bill-reference', $document)->render()])
            @include('documents.partials.bill-content', $document)
        </main>
    @empty
        <main class="page"><p>No bills for {{ $month->format('F Y') }}{{ $zone !== null ? ' in '.$zone : '' }}.</p></main>
    @endforelse
</body>
</html>

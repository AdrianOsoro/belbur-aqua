{{-- A month's bills in one document, one bill per printed page, for printing or saving as one PDF. --}}
@php($title = 'Water bills · '.$month->format('F Y').($zone !== null ? ' · '.$zone : ''))
<!DOCTYPE html>
<html lang="en">
<head>
    @include('documents.partials.head', ['title' => $title])
</head>
<body>
    <div class="toolbar">
        <a href="{{ url()->previous() }}">Back</a>
        <span style="margin-right:auto;padding:8px 0">{{ number_format(count($documents)) }} {{ \Illuminate\Support\Str::plural('bill', count($documents)) }}</span>
        <button type="button" onclick="window.print()">Print all / Save as PDF</button>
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

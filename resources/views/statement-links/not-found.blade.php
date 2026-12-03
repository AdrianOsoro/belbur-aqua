{{--
    What every statement link that does not work opens (StatementLinkController::notFound): a link that never existed,
    was typed wrong, or was stopped. One page for all of them, so it tells a guesser nothing.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Link not found · {{ $business['name'] }}</title>
    @include('statement-links.style')
</head>
<body>
    <main>
        <h1>This link does not work</h1>
        <p>It may have been typed wrong, or replaced by a newer link. Use the link in your latest water bill text, or ask {{ $business['name'] }} for your statement.</p>
        @if (filled($business['phone'] ?? null))
            <p>Call {{ $business['phone'] }}.</p>
        @endif
    </main>
</body>
</html>

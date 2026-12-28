{{-- Standalone print document: no app shell, so it prints cleanly and saves to PDF from the browser. --}}
@php($business = config('billing.business'))
<!DOCTYPE html>
<html lang="en">
<head>
    @include('documents.partials.head', ['title' => trim($__env->yieldContent('title'))])
</head>
<body>
    <div class="toolbar">
        {{-- Documents open in a new tab from the app: closing it returns there; opened directly, it goes back. --}}
        <a href="{{ url()->previous() }}" onclick="if (window.opener) { window.close(); return false; }">Back</a>
        @yield('toolbar')
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </div>
    <main class="page">
        @include('documents.partials.letterhead', ['title' => trim($__env->yieldContent('title')), 'reference' => $__env->yieldContent('reference')])
        @yield('content')
        <footer class="screen-only">Printed {{ now(config('app.business_timezone'))->format('j M Y, H:i') }}</footer>
    </main>
</body>
</html>

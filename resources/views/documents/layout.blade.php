{{-- Standalone print document: no app shell, so it prints cleanly and saves to PDF from the browser. --}}
@php($business = config('billing.business'))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ $business['name'] }}</title>
    <style>
        :root { --ink: #0f172a; --muted: #475569; --line: #cbd5e1; --brand: #0b2078; --accent: #0f766e; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #f1f5f9; }
        .page { max-width: 760px; margin: 24px auto; background: #fff; padding: 40px; border-radius: 8px; box-shadow: 0 1px 3px rgb(0 0 0 / .1); }
        .toolbar { max-width: 760px; margin: 16px auto 0; display: flex; gap: 8px; justify-content: flex-end; padding: 0 16px; }
        .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid var(--line); background: #fff; color: var(--ink); text-decoration: none; cursor: pointer; }
        .toolbar button { background: var(--accent); border-color: var(--accent); color: #fff; }
        header { display: flex; justify-content: space-between; gap: 24px; border-bottom: 2px solid var(--brand); padding-bottom: 16px; margin-bottom: 24px; }
        h1 { margin: 0; font-size: 0; }
        .logo { display: block; width: 220px; height: auto; margin-bottom: 8px; }
        h2 { margin: 0 0 4px; font-size: 18px; text-align: right; }
        .muted { color: var(--muted); }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 32px; margin-bottom: 24px; }
        .label { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
        table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
        th, td { padding: 8px 12px 8px 0; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }
        th:last-child, td:last-child { padding-right: 0; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); font-weight: 600; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .total td { font-weight: 700; font-size: 16px; border-bottom: 2px solid var(--ink); }
        .note { border: 1px solid var(--line); border-radius: 6px; padding: 12px 16px; margin-top: 8px; }
        footer { margin-top: 32px; font-size: 12px; color: var(--muted); text-align: center; }
        @media (max-width: 600px) { .page { padding: 20px; margin: 0; border-radius: 0; } .grid { grid-template-columns: 1fr; } header { flex-direction: column; } h2 { text-align: left; } }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .page { box-shadow: none; margin: 0; max-width: none; padding: 0; }
            @page { size: A4; margin: 16mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="{{ url()->previous() }}">Back</a>
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </div>
    <main class="page">
        <header>
            <div>
                <h1><img class="logo" src="{{ asset('images/brand/logo.png') }}" alt="{{ $business['name'] }}"></h1>
                @foreach (['address', 'phone', 'email'] as $field)
                    @if (filled($business[$field]))<div class="muted">{{ $business[$field] }}</div>@endif
                @endforeach
            </div>
            <div>
                <h2>@yield('title')</h2>
                @yield('reference')
            </div>
        </header>
        @yield('content')
        <footer>Printed {{ now(config('app.business_timezone'))->format('j M Y, H:i') }}</footer>
    </main>
</body>
</html>

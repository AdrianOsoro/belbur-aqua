{{-- Shared <head> for print documents. Needs $title. --}}
@php($business = config('billing.business'))
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ $business['name'] }}</title>
    <style>
        [data-money-mask] { display: none; }
        :root { --ink: #0f172a; --muted: #475569; --line: #cbd5e1; --brand: #0b2078; --accent: #0f766e; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #f1f5f9; }
        .page { max-width: 760px; margin: 24px auto; background: #fff; padding: 40px; border-radius: 8px; box-shadow: 0 1px 3px rgb(0 0 0 / .1); }
        .toolbar { max-width: 760px; margin: 16px auto 0; display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; padding: 0 16px; }
        .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid var(--line); background: #fff; color: var(--ink); text-decoration: none; cursor: pointer; }
        .toolbar button { background: var(--accent); border-color: var(--accent); color: #fff; }
        .toolbar .sizes { display: inline-flex; gap: 0; margin-right: auto; }
        .toolbar .sizes a { border-radius: 0; }
        .toolbar .sizes a:first-child { border-radius: 6px 0 0 6px; }
        .toolbar .sizes a:last-child { border-radius: 0 6px 6px 0; margin-left: -1px; }
        .toolbar .sizes a[aria-current] { background: #e6f4f1; border-color: var(--accent); color: #115e59; font-weight: 600; position: relative; }
        header { display: flex; justify-content: space-between; gap: 24px; border-bottom: 2px solid var(--brand); padding-bottom: 16px; margin-bottom: 24px; }
        h1 { margin: 0; font-size: 0; }
        .logo { display: block; width: 220px; height: auto; margin-bottom: 8px; }
        h2 { margin: 0 0 4px; font-size: 18px; text-align: right; }
        .muted { color: var(--muted); }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 32px; margin-bottom: 24px; }
        .label { font-size: 12px; font-weight: 600; color: var(--muted); }
        table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
        th, td { padding: 8px 12px 8px 0; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }
        th:last-child, td:last-child { padding-right: 0; }
        th { font-size: 12px; color: var(--muted); font-weight: 600; }
        /* The three things a reader looks for first (what to pay or what was paid, by when or when, and the
           reference), set larger than everything else on the page. */
        .headline { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 24px; }
        .headline > div { border: 1px solid var(--line); border-radius: 8px; padding: 12px 14px; }
        .headline .value { font-size: 22px; font-weight: 700; line-height: 1.2; font-variant-numeric: tabular-nums; }
        .headline .primary { border-color: var(--ink); border-width: 2px; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .total td { font-weight: 700; font-size: 16px; border-bottom: 2px solid var(--ink); }
        .note { border: 1px solid var(--line); border-radius: 6px; padding: 12px 16px; margin-top: 8px; }
        /* The meter register: the same rules as in resources/css/app.css (documents do not load it). */
        .meter-register { display: inline-flex; gap: 2px; padding: 3px; border-radius: 6px; background: #c3cad5; font-variant-numeric: tabular-nums; font-weight: 600; line-height: 1; vertical-align: middle; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .meter-register__cell { display: inline-flex; align-items: center; justify-content: center; width: 1.3em; height: 1.65em; border-radius: 3px; background: #0b1a3a; color: #fff; }
        .meter-register__cell--fraction { background: #a3201c; }
        .meter-register__cell--pad { color: rgb(255 255 255 / 0.4); }
        .meter-register__point { display: inline-flex; align-items: flex-end; padding-bottom: 0.15em; color: var(--ink); }
        .meter-register--sm { font-size: 13px; }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        footer { margin-top: 32px; font-size: 12px; color: var(--muted); text-align: center; }
        @media (max-width: 600px) { .page { padding: 20px; margin: 0; border-radius: 0; } .grid, .headline { grid-template-columns: 1fr; } header { flex-direction: column; } header > * { text-align: left; } h2 { text-align: left; } table { display: block; overflow-x: auto; } th, td { font-size: 12px; padding-left: 4px; padding-right: 4px; } /* A wide table marked "stack" turns each row into a small card on a phone instead of scrolling sideways:
           cells sit on a three-column grid, a "wide" cell takes the whole line, and data-label names the figure. */
           table.stack { display: table; overflow: visible; } table.stack thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); }
           table.stack tr { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px 12px; padding: 12px 0; border-bottom: 1px solid var(--line); }
           table.stack td { display: block; border: 0; padding: 0; font-size: 14px; text-align: left; } table.stack td.wide { grid-column: 1 / -1; } table.stack td.pair { grid-column: span 2; }
           table.stack td[data-label]::before { content: attr(data-label); display: block; font-size: 12px; font-weight: 600; color: var(--muted); }
           table.stack td.phone-hidden { display: none; } }
        @media print {
            .screen-only { display: none; }
            body { background: #fff; }
            .toolbar { display: none; }
            .page { box-shadow: none; margin: 0; max-width: none; padding: 0; }
            @page { size: A4; margin: 16mm; }
            .page + .page { break-before: page; }
        }
    </style>

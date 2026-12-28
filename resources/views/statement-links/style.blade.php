{{-- Styles for the public statement pages (statement-links/*): inline, because their Content-Security-Policy allows
     no other source. Prints cleanly (the browser's own Print or Share → Print saves it as a PDF). --}}
<style>
    :root { --ink: #0f172a; --muted: #475569; --line: #cbd5e1; --paper: #fff; --page: #f1f5f9; --accent: #0f766e; --owed: #0f172a; --credit: #166534; }
    @media (prefers-color-scheme: dark) {
        :root { --ink: #e2e8f0; --muted: #94a3b8; --line: #334155; --paper: #0f172a; --page: #020617; --accent: #5eead4; --owed: #f8fafc; --credit: #86efac; }
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--page); color: var(--ink); font: 16px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
    main { max-width: 44rem; margin: 0 auto; padding: 24px 16px 48px; }
    h1 { font-size: 1.4rem; margin: 0 0 4px; }
    h2 { font-size: 1.05rem; margin: 0 0 8px; }
    p { color: var(--muted); margin: 0 0 8px; }
    a { color: var(--accent); }
    .card { background: var(--paper); border: 1px solid var(--line); border-radius: 10px; padding: 16px; margin-top: 16px; }
    .balance { font-size: 1.6rem; font-weight: 700; color: var(--owed); font-variant-numeric: tabular-nums; }
    .balance.credit { color: var(--credit); }
    .pay dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 8px 0 0; }
    .pay dt { color: var(--muted); }
    .pay dd { margin: 0; font-weight: 600; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .pay dd.account { white-space: nowrap; }
    @media (max-width: 22rem) { .pay dl { grid-template-columns: 1fr; gap: 0; } .pay dd { margin-bottom: 8px; } }
    .muted { color: var(--muted); font-size: 0.875rem; }
    [data-money-mask] { display: none; }
    .tabular-nums { font-variant-numeric: tabular-nums; }
    .whitespace-nowrap { white-space: nowrap; }
    table.ba-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
    .ba-table th, .ba-table td { padding: 8px 8px 8px 0; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }
    .ba-table th { font-size: 0.75rem; color: var(--muted); font-weight: 600; }
    .ba-table .num { text-align: right; white-space: nowrap; }
    @media (max-width: 34rem) {
        .ba-table-stack thead { display: none; }
        .ba-table-stack tr { display: block; padding: 8px 0; border-bottom: 1px solid var(--line); }
        .ba-table-stack td { display: flex; justify-content: space-between; gap: 12px; border: 0; padding: 2px 0; }
        .ba-table-stack td.num { text-align: right; }
        .ba-table-stack td[data-label]::before { content: attr(data-label); color: var(--muted); font-weight: 400; }
    }
    @media print {
        body { background: #fff; color: #000; }
        main { max-width: none; padding: 0; }
        .card { border: 0; padding: 0; margin-top: 16px; }
        .no-print { display: none; }
    }
</style>

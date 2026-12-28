{{--
    The public receipt check (ReceiptVerifyController): what a receipt's QR code opens. Standalone, no app shell,
    no login. The check itself is resources/js/receipt-verify-page.js, in the browser: the receipt's details stay
    after the "#" in the link and are never sent here.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Check a receipt · {{ $business['name'] }}</title>
    <style>
        :root { --ink: #0f172a; --muted: #475569; --line: #cbd5e1; --paper: #fff; --page: #f1f5f9; --ok: #166534; --ok-bg: #dcfce7; --bad: #991b1b; --bad-bg: #fee2e2; --warn: #92400e; --warn-bg: #fef3c7; --accent: #0f766e; }
        @media (prefers-color-scheme: dark) {
            :root { --ink: #e2e8f0; --muted: #94a3b8; --line: #334155; --paper: #0f172a; --page: #020617; --ok: #86efac; --ok-bg: #052e16; --bad: #fca5a5; --bad-bg: #450a0a; --warn: #fcd34d; --warn-bg: #451a03; --accent: #5eead4; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--ink); font: 16px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 40rem; margin: 0 auto; padding: 24px 16px 48px; }
        h1 { font-size: 1.5rem; margin: 0 0 4px; }
        h2 { font-size: 1.05rem; margin: 28px 0 6px; }
        p, li { color: var(--muted); }
        .card { background: var(--paper); border: 1px solid var(--line); border-radius: 10px; padding: 16px; margin-top: 16px; }
        .verdict { border-width: 2px; }
        .verdict h2 { margin: 0 0 6px; font-size: 1.35rem; }
        .verdict p { color: var(--ink); margin: 0; }
        .verdict.genuine { border-color: var(--ok); background: var(--ok-bg); } .verdict.genuine h2 { color: var(--ok); }
        .verdict.altered, .verdict.unreadable { border-color: var(--bad); background: var(--bad-bg); } .verdict.altered h2, .verdict.unreadable h2 { color: var(--bad); }
        .verdict.unknown_key, .verdict.broken { border-color: var(--warn); background: var(--warn-bg); } .verdict.unknown_key h2, .verdict.broken h2 { color: var(--warn); }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 12px 0 0; }
        @media (max-width: 30rem) { dl { grid-template-columns: 1fr; gap: 0; } dd { margin-bottom: 8px; } }
        dt { color: var(--muted); } dd { margin: 0; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        label { display: block; font-weight: 600; margin-bottom: 6px; }
        textarea { width: 100%; min-height: 4.5rem; font: 14px ui-monospace, monospace; padding: 8px; border: 1px solid var(--line); border-radius: 6px; background: var(--paper); color: var(--ink); }
        button { margin-top: 8px; font: inherit; padding: 8px 16px; border-radius: 6px; border: 1px solid var(--accent); background: var(--accent); color: var(--paper); cursor: pointer; }
        code { font: 13px ui-monospace, monospace; overflow-wrap: anywhere; }
    </style>
    @vite('resources/js/receipt-verify.js')
</head>
<body>
    <main>
        <h1>Check a {{ $business['name'] }} receipt</h1>
        <p>Scan the QR code on a payment receipt with your phone's camera, or paste the link from it below.</p>

        @if ($keys === [])
            <div class="card verdict broken" role="status">
                <h2>Receipt checking is not set up</h2>
                <p>This site has no receipt key yet, so it cannot check receipts. Ask the office to confirm a receipt.</p>
            </div>
        @else
            <div id="receipt-check" data-keys="{{ json_encode($keys) }}">
                <div class="card verdict" data-verdict role="status" aria-live="polite" hidden></div>
                <form class="card" data-form>
                    <label for="receipt-code">Receipt link or code</label>
                    <textarea id="receipt-code" name="code" autocomplete="off" spellcheck="false" placeholder="https://…/verify#1~…"></textarea>
                    <button type="submit">Check</button>
                </form>
            </div>
            <noscript><div class="card verdict broken"><h2>JavaScript is off</h2><p>This page checks receipts with JavaScript, on your device. Turn it on, or ask the office to confirm the receipt.</p></div></noscript>
        @endif

        <h2>What "Genuine receipt" proves</h2>
        <ul>
            <li>{{ $business['name'] }}'s billing system issued a receipt with exactly these details: the receipt number, the amount, the date paid, the customer number and how it was paid. None of them has been changed since.</li>
            <li>The check runs on your phone or computer. The receipt's details are not sent to anyone, and once this page has loaded it works without a connection.</li>
        </ul>

        <h2>What it does not prove</h2>
        <ul>
            <li><strong>That the payment still stands.</strong> If a payment is reversed after its receipt was printed (for example, money recorded on the wrong account and moved), the printed receipt still shows as genuine here. To be sure a receipt is still valid, ask the office{{ filled($business['phone'] ?? null) ? ' on '.$business['phone'] : '' }} with the receipt number.</li>
            <li>Who paid, or what the account owes today. The code holds the customer number only: no names or phone numbers.</li>
            <li>A receipt with no QR code is not a fake: receipts printed before this check began have none. Ask the office about those.</li>
        </ul>

        @if ($keys !== [])
            <h2>{{ $business['name'] }}'s receipt {{ count($keys) === 1 ? 'key' : 'keys' }}</h2>
            <p>Each code names the key that signed it (its first 8 characters). Auditors can check codes on their own computer with these and the receipt-verify tool.</p>
            <ul>
                @foreach ($keys as $key)
                    <li><code>{{ $key }}</code> @if ($loop->first && \App\Support\ReceiptSignature::enabled()) (current)@endif</li>
                @endforeach
            </ul>
        @endif
    </main>
</body>
</html>

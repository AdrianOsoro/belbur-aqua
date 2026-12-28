{{--
    A customer's own statement (StatementLinkController::show), opened from the link in their texts. Standalone: no app
    shell, no login, no script (its Content-Security-Policy allows none). The first name and the last digits of the
    phone only: anyone the text is forwarded to can open it.
--}}
@php
    $sign = \App\Support\Decimal::compare($balance, '0');
    // A meter figure as on the dial: "1245" or "1245.5", never "1,245.00" (as the bill text).
    $dial = function (string $value): string {
        $plain = \App\Support\Decimal::normalize($value, 2);

        return str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
    };
    // When to pay: the earliest day a bill still open was due.
    $firstDue = $sign > 0 ? collect($bills)->filter(fn ($bill) => \App\Support\Decimal::compare((string) $bill->total_charges, (string) ($bill->allocated_amount ?? '0')) > 0)->min('due_date') : null;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>Your water account · {{ $business['name'] }}</title>
    @include('statement-links.style')
</head>
<body>
    <main>
        <p class="muted">{{ $business['name'] }}</p>
        <h1>{{ $firstName }}, your water account</h1>
        <p>{{ collect(['Customer number '.$customerNumber, $phoneEnding !== null ? 'texts go to the phone ending '.$phoneEnding : null, 'as at '.$asAt->format('j M Y')])->filter()->join(' · ') }}</p>

        <section class="card" aria-labelledby="balance-heading">
            <h2 id="balance-heading">Balance today</h2>
            <div @class(['balance', 'credit' => $sign < 0])>
                @if ($sign === 0)
                    Fully paid
                @else
                    <x-ui.money :amount="ltrim($balance, '-')" /> {{ $sign > 0 ? 'to pay' : 'in credit' }}
                @endif
            </div>
            @if ($firstDue)
                <p>{{ $firstDue->toDateString() < $asAt->toDateString() ? 'Please pay now. Some of it was due on '.$firstDue->format('j M Y').'.' : 'Please pay by '.$firstDue->format('j M Y').'.' }}</p>
            @endif
        </section>

        @if ($ways !== [])
            <section class="card pay" aria-labelledby="pay-heading">
                <h2 id="pay-heading">How to pay</h2>
                <p>M-Pesa: Lipa na M-Pesa, Pay Bill.</p>
                @if (count($ways) > 1)<p>Use either of these. Both go to your account.</p>@endif
                @foreach ($ways as $way)
                    @if ($way['recommended'])<p><strong>Recommended</strong></p>@elseif (! $loop->first)<p><strong>Or</strong></p>@endif
                    <dl>
                        <dt>Business number</dt><dd>{{ $way['paybill'] }}</dd>
                        <dt>Account number</dt><dd class="account">{{ $way['account'] }}</dd>
                    </dl>
                @endforeach
            </section>
        @endif

        <section class="card" aria-labelledby="bills-heading">
            <h2 id="bills-heading">Latest bills</h2>
            @if ($bills === [])
                <p>No bills yet.</p>
            @else
                <table class="ba-table ba-table-stack">
                    <thead><tr><th>Month</th><th>Meter</th><th class="num">Used</th><th class="num">Bill</th><th>Due</th><th>Paid</th></tr></thead>
                    <tbody>
                        @foreach ($bills as $bill)
                            @php
                                $paid = \App\Support\Decimal::normalize((string) ($bill->allocated_amount ?? '0'));
                                $left = \App\Support\Decimal::subtract((string) $bill->total_charges, $paid);
                            @endphp
                            <tr>
                                <td data-label="Month"><strong>{{ $bill->billing_period->format('M Y') }}</strong></td>
                                <td data-label="Meter">
                                    @if ($bill->meterReading?->is_estimated)
                                        Not read (estimated)
                                    @else
                                        {{ $dial((string) $bill->previous_reading) }} to {{ $dial((string) $bill->current_reading) }}
                                    @endif
                                </td>
                                <td class="num" data-label="Used">{{ $dial((string) $bill->consumption) }} m3</td>
                                <td class="num" data-label="Bill"><x-ui.money :amount="$bill->total_charges" /></td>
                                <td data-label="Due">{{ $bill->due_date->format('j M Y') }}</td>
                                <td data-label="Paid">
                                    @if (\App\Support\Decimal::compare($left, '0') <= 0)
                                        Paid
                                    @elseif ($sign <= 0)
                                        Covered by credit
                                    @elseif (\App\Support\Decimal::compare($paid, '0') > 0)
                                        Part paid
                                    @else
                                        Not yet
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section class="card" aria-labelledby="statement-heading">
            <h2 id="statement-heading">Statement{{ $all ? '' : ': the last 12 months' }}</h2>
            <p class="muted">Newest first. Bills, payments and other changes to your account, with the balance after each.</p>
            @if ($entries->isEmpty())
                <p>Nothing in this time.</p>
            @else
                <table class="ba-table ba-table-stack">
                    <thead><tr><th>Date</th><th>Entry</th><th>Reference</th><th class="num">Charged</th><th class="num">Paid</th><th class="num">Balance</th></tr></thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            @php($reference = \App\Queries\BillingDocuments::publicReference($entry['type'], $entry['reference'] ?? null))
                            <tr>
                                <td data-label="Date" class="whitespace-nowrap"><strong>{{ \Illuminate\Support\Carbon::parse($entry['date'])->format('j M Y') }}</strong></td>
                                <td data-label="Entry">{{ \App\Queries\BillingDocuments::publicLabel($entry['type']) }}</td>
                                <td data-label="Reference">{{ $reference ?? '-' }}</td>
                                <td class="num" data-label="Charged">
                                    @if (\App\Support\Decimal::compare($entry['debit'], '0') > 0)
                                        <x-ui.money :amount="$entry['debit']" />
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="num" data-label="Paid">
                                    @if (\App\Support\Decimal::compare($entry['credit'], '0') > 0)
                                        <x-ui.money :amount="$entry['credit']" />
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="num" data-label="Balance">
                                    <x-ui.money :amount="ltrim($entry['balance'], '-')" />
                                    @if (\App\Support\Decimal::compare($entry['balance'], '0') < 0) credit @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
            @if (! $all && $hidden > 0)
                <p class="no-print"><a href="{{ route('statement-links.show', ['token' => $token, 'all' => 1]) }}">Show all {{ $hidden }} older {{ \Illuminate\Support\Str::plural('entry', $hidden) }}</a></p>
            @endif
        </section>

        <section class="card no-print" aria-labelledby="keep-heading">
            <h2 id="keep-heading">Keep a copy</h2>
            @if ($pdf)
                <p><a href="{{ route('statement-links.pdf', ['token' => $token]) }}">Download the full statement (PDF)</a></p>
            @endif
            <p>Or use your browser's Print or Share, then Print, to save this page.</p>
        </section>

        <p class="muted">This page is for {{ $firstName }}'s account only. Anyone with this link can see it, so share it only with people you trust. Questions: {{ $business['name'] }}@if (filled($business['phone'] ?? null)), <a href="tel:{{ preg_replace('/[^0-9+]/', '', $business['phone']) }}">{{ $business['phone'] }}</a>@endif.</p>
    </main>
</body>
</html>

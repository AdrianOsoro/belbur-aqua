@extends('documents.layout')

@php
    use App\Support\Decimal;
    $money = fn (string $amount): string => 'KES '.Decimal::format($amount);
    $keptSign = Decimal::compare($kept, '0');
@endphp

@section('title', 'Money flow')

@section('reference')
    <div class="num">{{ $month->format('F Y') }}</div>
@endsection

@section('content')
    <div class="grid">
        <div>
            <div class="label">Money in</div>
            <div><strong>{{ $money($totalIn) }}</strong></div>
            <div class="muted">Payments received, less any reversed</div>
        </div>
        <div>
            <div class="label">Money out</div>
            <div><strong>{{ $money($totalOut) }}</strong></div>
            <div class="muted">Expenses recorded</div>
        </div>
        <div>
            <div class="label">{{ $keptSign < 0 ? 'Spent more than came in' : 'Kept' }}</div>
            <div><strong>{{ $money(ltrim($kept, '-')) }}</strong></div>
        </div>
    </div>

    <table>
        <thead><tr><th>Money in, by how it was paid</th><th class="num">Amount</th><th class="num">Share</th></tr></thead>
        <tbody>
            @forelse ($in as $row)
                <tr><td>{{ $row['label'] }}</td><td class="num">{{ $money($row['amount']) }}</td><td class="num">{{ $row['share'] ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="3" class="muted">No payments this month.</td></tr>
            @endforelse
            <tr class="total"><td>Total in</td><td class="num">{{ $money($totalIn) }}</td><td></td></tr>
        </tbody>
    </table>

    <table>
        <thead><tr><th>Money out, by what it was spent on</th><th class="num">Amount</th><th class="num">Share</th></tr></thead>
        <tbody>
            @forelse ($out as $row)
                <tr><td>{{ $row['label'] }}</td><td class="num">{{ $money($row['amount']) }}</td><td class="num">{{ $row['share'] ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="3" class="muted">No expenses recorded this month.</td></tr>
            @endforelse
            <tr class="total"><td>Total out</td><td class="num">{{ $money($totalOut) }}</td><td></td></tr>
        </tbody>
    </table>
@endsection

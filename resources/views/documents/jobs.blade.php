@extends('documents.layout')

@section('title', 'Field job list')

@section('reference')
    <div class="num">{{ $orders->count() }} open {{ Str::plural('job', $orders->count()) }}@if ($zone) · {{ $zone }}@endif</div>
@endsection

@section('content')
    <table class="stack">
        <thead><tr><th>Job</th><th>Customer and place</th><th>Details</th><th>Who / by</th><th style="width:22%">Done (what, date, sign)</th></tr></thead>
        <tbody>
            @forelse ($orders as $order)
                <tr>
                    <td class="wide"><strong>{{ $order->number() }}</strong><br>{{ $order->typeLabel() }}@if ($order->priority === 'URGENT')<br><strong>URGENT</strong>@endif</td>
                    <td class="wide" data-label="Customer and place">
                        @if ($order->customer){{ $order->customer->name }}<br>{{ $order->customer->customer_number }}@if ($order->customer->phone) · {{ $order->customer->phone }}@endif<br>@endif
                        @if ($order->connection){{ $order->connection->connection_number }}@if (\App\Models\Connection::usableAddress($order->connection->address)) · {{ \App\Models\Connection::usableAddress($order->connection->address) }}@endif<br>@endif
                        {{ $order->zone }}
                    </td>
                    <td class="wide" data-label="Details">{{ $order->title }}@if ($order->description)<br><span class="muted">{{ Str::limit($order->description, 160) }}</span>@endif</td>
                    <td class="wide" data-label="Who / by">{{ $order->assignee ?? '' }}<br>{{ $order->due_on?->format('j M') }}</td>
                    <td class="phone-hidden"></td>
                </tr>
            @empty
                <tr><td colspan="5" class="wide">No open jobs.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection

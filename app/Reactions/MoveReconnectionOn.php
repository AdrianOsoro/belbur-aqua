<?php

namespace App\Reactions;

use App\Events\PaymentRecorded;
use App\Jobs\AdvanceReconnections;
use App\Models\Connection;

/**
 * A disconnected customer paying: move their reconnection on once the payment is committed (and, should that
 * job be lost, reconnections:advance does it within 10 minutes).
 */
final class MoveReconnectionOn
{
    public function handle(PaymentRecorded $event): void
    {
        if (config('billing.reconnection_automatic', false)
            && Connection::query()->where('customer_id', $event->customer->id)->where('status', 'DISCONNECTED')->exists()) {
            AdvanceReconnections::dispatch($event->customer->id)->afterCommit();
        }
    }
}

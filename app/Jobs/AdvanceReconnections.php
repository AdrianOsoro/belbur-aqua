<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\ReconnectionService;
use App\Support\Automation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued after a payment by a customer with a disconnected connection: moves their reconnection on
 * (request, then approval and the field job) as soon as the money allows. The reconnections:advance
 * sweep catches anything this misses, so it is not retried.
 */
class AdvanceReconnections implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $customerId) {}

    public function handle(ReconnectionService $reconnections): void
    {
        if (($customer = Customer::query()->find($this->customerId)) !== null) {
            Automation::asSystem(fn () => $reconnections->advanceAutomatically($customer));
        }
    }
}

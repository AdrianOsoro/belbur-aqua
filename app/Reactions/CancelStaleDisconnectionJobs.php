<?php

namespace App\Reactions;

use App\Events\PaymentRecorded;
use App\Queries\CollectionsWorklist;

/** Paid enough to stop being due: take the customer off the field list straight away. */
final class CancelStaleDisconnectionJobs
{
    public function __construct(private readonly CollectionsWorklist $worklist) {}

    public function handle(PaymentRecorded $event): void
    {
        $this->worklist->cancelStaleDisconnectionJobs($event->customer->id);
    }
}

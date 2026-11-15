<?php

namespace App\Reactions;

use App\Events\BillIssued;
use App\Sms\CustomerNotifications;

/** The bill text (or held for review): queued in the transaction, sent after commit, never blocks the bill. */
final class TextNewBill
{
    public function __construct(private readonly CustomerNotifications $notifications) {}

    public function handle(BillIssued $event): void
    {
        $this->notifications->billIssued($event->bill);
    }
}

<?php

namespace App\Reactions;

use App\Events\PaymentRecorded;
use App\Sms\CustomerNotifications;

/** The receipt text: queued in the transaction, sent after commit, and never blocks the payment. */
final class ThankForPayment
{
    public function __construct(private readonly CustomerNotifications $notifications) {}

    public function handle(PaymentRecorded $event): void
    {
        if ($event->thankCustomer) {
            $this->notifications->paymentReceived($event->payment);
        }
    }
}

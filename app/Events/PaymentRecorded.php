<?php

namespace App\Events;

use App\Models\Customer;
use App\Models\Payment;

/**
 * A payment was recorded and allocated (PaymentService), inside its transaction with the customer locked. What
 * follows from it lives in its own place (App\Reactions, registered in AppServiceProvider) instead of inside the
 * payment code: collections, reconnection and the thank-you text each change for their own reasons.
 */
final class PaymentRecorded
{
    public function __construct(
        public readonly Payment $payment,
        public readonly Customer $customer,
        // False for a receipt re-dated out of a closed month (or a move of one): no thank-you text for it.
        public readonly bool $thankCustomer,
    ) {}
}

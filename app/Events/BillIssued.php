<?php

namespace App\Events;

use App\Models\Bill;

/** A bill was issued (BillingService), inside its transaction, after any credit was applied to it. */
final class BillIssued
{
    public function __construct(public readonly Bill $bill) {}
}

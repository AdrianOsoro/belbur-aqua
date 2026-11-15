<?php

use App\Events\BillIssued;
use App\Events\PaymentRecorded;
use App\Reactions\CancelStaleDisconnectionJobs;
use App\Reactions\MoveReconnectionOn;
use App\Reactions\TextNewBill;
use App\Reactions\ThankForPayment;
use Illuminate\Support\Facades\Event;

/*
 * What follows a payment or a bill runs in this order (AppServiceProvider): the field list is updated before
 * the reconnection moves on, and the text goes last. Each reaction's own behaviour is tested where it matters
 * (collections, reconnection and messaging tests).
 */
it('runs the reactions to a payment and a bill once each, in order', function () {
    expect(Event::getRawListeners()[PaymentRecorded::class])->toBe([CancelStaleDisconnectionJobs::class, MoveReconnectionOn::class, ThankForPayment::class])
        ->and(Event::getRawListeners()[BillIssued::class])->toBe([TextNewBill::class]);
});

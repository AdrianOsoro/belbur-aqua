<?php

use App\Sms\SkipReason;

it('reads why a text was skipped from its wording, as the retry rules used to', function (?string $error, SkipReason $reason, bool $retryable) {
    expect(SkipReason::fromError($error))->toBe($reason)
        ->and(in_array($reason, SkipReason::RETRYABLE, true))->toBe($retryable);
})->with([
    ['No valid mobile number on the customer\'s account.', SkipReason::NoPhone, true],
    ['Not sent: out of date, it waited more than 2 days.', SkipReason::OutOfDate, true],
    // Not "out of date" for the old LIKE 'Not sent: out of date%' either: never sent again.
    ['Not sent: that text is out of date.', SkipReason::Other, false],
    ['Not sent: the customer no longer owes anything.', SkipReason::NoLongerOwes, true],
    ['Not sent: the customer is no longer due for disconnection (paid, on a plan or on hold).', SkipReason::NoLongerDue, true],
    ['Not sent: this kind of text was switched off in Settings.', SkipReason::KindSwitchedOff, true],
    ['Not sent: the customer has a disconnection warning, which says what is owed.', SkipReason::HasWarning, true],
    ['Not sent: the customer was already warned recently.', SkipReason::WarnedRecently, true],
    ['Not sent: the bill is paid, or the customer is on a plan or hold.', SkipReason::PaidOrProtected, true],
    ['Not sent: skipped by Head Admin when approving bill texts.', SkipReason::SkippedByStaff, false],
    ['Not sent: the payment was reversed.', SkipReason::Other, false],
    [null, SkipReason::Other, false],
]);

<?php

namespace App\Sms;

/**
 * Why a text was not sent (sms_messages.skip_reason), as a value instead of the wording of its error.
 *
 * Whether a skipped text may be queued again used to be decided by matching the start of its error text
 * ("Not sent: out of date%") in three places, which had drifted apart. The wording can now change freely: rules
 * read this. The error text stays as written, for staff.
 */
enum SkipReason: string
{
    case NoPhone = 'no_phone';
    case OutOfDate = 'out_of_date';
    case NoLongerOwes = 'no_longer_owes';
    case NoLongerDue = 'no_longer_due';
    case KindSwitchedOff = 'kind_switched_off';
    case HasWarning = 'has_warning';
    case WarnedRecently = 'warned_recently';
    case PaidOrProtected = 'paid_or_protected';
    case SkippedByStaff = 'skipped_by_staff';
    case OpeningBalanceUnconfirmed = 'opening_balance_unconfirmed';
    case Other = 'other';

    /**
     * Skipped for a reason that no longer holds when the same text is due again: queued again then (a
     * collections text that never reached the customer used to count as sent for ever).
     */
    public const RETRYABLE = [
        self::NoPhone, self::OutOfDate, self::NoLongerOwes, self::NoLongerDue, self::KindSwitchedOff,
        self::HasWarning, self::WarnedRecently, self::PaidOrProtected,
        // (Due again once the go-live checklist confirms the balance: the morning run queues it then.)
        self::OpeningBalanceUnconfirmed,
    ];

    /** Error-text prefixes, checked in order (the first match wins); anything else is Other. */
    private const PREFIXES = [
        'No valid mobile number' => self::NoPhone,
        'Not sent: out of date' => self::OutOfDate,
        'Not sent: the customer no longer owes' => self::NoLongerOwes,
        'Not sent: the customer is no longer due' => self::NoLongerDue,
        'Not sent: this kind of text was switched off' => self::KindSwitchedOff,
        'Not sent: the customer has a disconnection warning' => self::HasWarning,
        'Not sent: the customer was already warned recently' => self::WarnedRecently,
        'Not sent: the bill is paid, or the customer is on a plan or hold' => self::PaidOrProtected,
        'Not sent: skipped by ' => self::SkippedByStaff,
        'Not sent: the opening balance is not confirmed' => self::OpeningBalanceUnconfirmed,
    ];

    /** The reason for a skip with this error text. */
    public static function fromError(?string $error): self
    {
        foreach (self::PREFIXES as $prefix => $reason) {
            if (str_starts_with((string) $error, $prefix)) {
                return $reason;
            }
        }

        return self::Other;
    }

    /** @return list<string> */
    public static function retryableValues(): array
    {
        return array_map(fn (self $reason) => $reason->value, self::RETRYABLE);
    }
}

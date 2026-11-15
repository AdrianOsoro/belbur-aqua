<?php

namespace App\Enums;

/** A bill's payment state (bills.status, checked by the database). */
enum BillStatus: string
{
    case Unpaid = 'UNPAID';
    case PartiallyPaid = 'PARTIALLY_PAID';
    case Paid = 'PAID';
    // Allowed by the database but never set by the app.
    case Void = 'VOID';

    /** Bills with money still owed on them. */
    public const OPEN = [self::Unpaid, self::PartiallyPaid];

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Unpaid',
            self::PartiallyPaid => 'Partly paid',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }

    /** Flux badge colour. */
    public function color(): string
    {
        return match ($this) {
            self::Unpaid => 'red',
            self::PartiallyPaid => 'amber',
            self::Paid => 'green',
            self::Void => 'zinc',
        };
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_map(fn (self $status) => $status->value, self::OPEN);
    }
}

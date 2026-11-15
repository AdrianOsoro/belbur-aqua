<?php

namespace App\Enums;

/** What an account adjustment does to the balance (account_adjustments.type). */
enum AdjustmentType: string
{
    // Debt from before go-live, due at once.
    case OpeningBalance = 'OPENING_BALANCE';
    // The customer owes more (a charge typed by hand, a refund paid out).
    case DebitAdjustment = 'DEBIT_ADJUSTMENT';
    // The customer owes less (a write-off, an undo, a waived fee).
    case CreditAdjustment = 'CREDIT_ADJUSTMENT';

    public function label(): string
    {
        return match ($this) {
            self::OpeningBalance => 'Opening balance',
            self::DebitAdjustment => 'Debit: customer owes more',
            self::CreditAdjustment => 'Credit: customer owes less',
        };
    }

    public function isDebit(): bool
    {
        return $this !== self::CreditAdjustment;
    }
}

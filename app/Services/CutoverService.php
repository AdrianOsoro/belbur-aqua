<?php

namespace App\Services;

use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\CutoverChecklist;
use App\Support\ActivityLog;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Go-live steps for customers migrated from the spreadsheet: verify each meter's opening reading
 * (the baseline for its first bill) and confirm each customer's opening balance once.
 */
class CutoverService
{
    public function __construct(private AccountAdjustmentService $adjustments) {}

    /**
     * Confirm the installation's opening reading, correcting it if it is still unused. Once any
     * reading has been recorded against the meter, the baseline can only be confirmed as-is.
     */
    public function verifyOpeningReading(MeterInstallation $installation, string $reading, User $actor, ?string $reason = null): CutoverEvent
    {
        try {
            $reading = Decimal::nonNegative($reading, 4);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['openingReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
        }

        return DB::transaction(function () use ($installation, $reading, $actor, $reason) {
            $connectionId = MeterInstallation::query()->whereKey($installation->id)->value('connection_id');
            $customer = Customer::query()->whereHas('connections', fn ($query) => $query->whereKey($connectionId))->lockForUpdate()->firstOrFail();
            $actor = Staff::admin($actor);
            $installation = MeterInstallation::query()->lockForUpdate()->findOrFail($installation->id);
            // A replacement meter was fitted by staff with its own starting reading: nothing was imported to verify.
            if (MeterInstallation::query()->where('connection_id', $installation->connection_id)->whereNotNull('removed_at')->exists()) {
                throw ValidationException::withMessages(['openingReading' => 'This meter replaced an earlier one: its starting reading was set when it was fitted, not imported. Use Reading Corrections if it is wrong.']);
            }
            // A connection staff added after the import: nothing was imported for it either.
            $imported = MeterInstallation::query()->whereKey($installation->id);
            CutoverChecklist::onlyImportedConnections($imported);
            if (! $imported->exists()) {
                throw ValidationException::withMessages(['openingReading' => 'This connection was added by staff after the import: its starting reading was set when it was added, not imported. Use Reading Corrections if it is wrong.']);
            }
            $verified = CutoverEvent::query()->where('meter_installation_id', $installation->id)->where('type', CutoverEvent::OPENING_READING)->lockForUpdate()->first();
            if ($verified !== null) {
                // A verified opening reading can still be corrected while nothing has been read against it: a typo
                // confirmed in bulk otherwise blocked the meter for good (too high) or overbilled it (too low).
                if (Decimal::compare((string) $installation->initial_reading, $reading, 4) === 0 || $installation->readings()->exists()) {
                    throw ValidationException::withMessages(['openingReading' => 'This opening reading is already verified'
                        .($installation->readings()->exists() ? ' and readings are recorded against it. Use Reading Corrections instead.' : '.')]);
                }
                if (blank($reason)) {
                    throw ValidationException::withMessages(['openingReading' => 'Give a reason for correcting the verified opening reading.']);
                }
                $previous = (string) $installation->initial_reading;
                $installation->update(['initial_reading' => $reading]);
                $verified->update(['previous_value' => $previous, 'confirmed_value' => $reading, 'reason' => trim((string) $reason), 'recorded_by' => $actor->id]);
                ActivityLog::record('corrected', $installation, ['initial_reading' => [$previous, $reading]], 'Verified opening reading corrected: '.trim((string) $reason));

                return $verified;
            }

            $previous = (string) $installation->initial_reading;
            $changed = Decimal::compare($previous, $reading, 4) !== 0;
            if ($changed) {
                if ($installation->readings()->exists()) {
                    throw ValidationException::withMessages(['openingReading' => 'Readings are already recorded against this meter, so its opening reading can no longer change. Use Reading Corrections instead.']);
                }
                if (blank($reason)) {
                    throw ValidationException::withMessages(['openingReading' => 'Give a reason for changing the opening reading.']);
                }
                $installation->update(['initial_reading' => $reading]);
            }

            return CutoverEvent::query()->create([
                'customer_id' => $customer->id, 'meter_installation_id' => $installation->id,
                'type' => CutoverEvent::OPENING_READING, 'previous_value' => $changed ? $previous : null,
                'confirmed_value' => $reading, 'reason' => filled($reason) ? trim($reason) : null, 'recorded_by' => $actor->id,
            ]);
        });
    }

    /**
     * Confirm a customer's reconciled opening balance once. Positive = the customer owes
     * (OPENING_BALANCE), negative = credit (CREDIT_ADJUSTMENT), zero = nothing owed.
     */
    public function confirmOpeningBalance(Customer $customer, string $amount, CarbonInterface $asOf, User $actor, string $reason, bool $postOverHandAdjustments = false): CutoverEvent
    {
        // Cents only (100.005 was rounded quietly).
        if (preg_match('/\.\d{3,}\s*\z/', trim($amount)) === 1) {
            throw ValidationException::withMessages(['openingBalance' => 'Enter the opening balance in shillings and cents (at most 2 decimals).']);
        }
        try {
            $amount = Decimal::normalize($amount, 2);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['openingBalance' => 'Enter the opening balance as a plain amount, negative for credit.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['openingBalance' => 'Note where this balance was reconciled from.']);
        }

        return DB::transaction(function () use ($customer, $amount, $asOf, $actor, $reason, $postOverHandAdjustments) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            if (CutoverEvent::query()->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_BALANCE)->exists()) {
                throw ValidationException::withMessages(['openingBalance' => 'This customer\'s opening balance is already confirmed. Use an account adjustment for later changes.']);
            }

            $adjustment = null;
            // Adjustments already typed by hand. Linked, never posted on top, only when they are the opening
            // balance: an opening balance typed by hand (the confirmed amount must be it, or it with the hand
            // adjustments since), or hand debits and credits coming to exactly the confirmed amount (the sheet's
            // debt or credit typed as an adjustment). Any other hand adjustment is a charge or correction of its
            // own, and the confirmed amount is posted as usual (one was taken as the opening balance, and the
            // sheet's debt was lost).
            $hand = AccountAdjustment::query()->where('customer_id', $customer->id)->whereNull('category')
                ->whereIn('type', ['OPENING_BALANCE', 'DEBIT_ADJUSTMENT', 'CREDIT_ADJUSTMENT'])
                ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%'))->orderBy('id')->get();
            $signed = fn (AccountAdjustment $a) => $a->type === 'CREDIT_ADJUSTMENT' ? Decimal::subtract('0', (string) $a->amount) : (string) $a->amount;
            $position = $hand->reduce(fn (string $sum, AccountAdjustment $a) => Decimal::add($sum, $signed($a)), '0.00');
            $typed = $hand->where('type', 'OPENING_BALANCE');
            $typedAmount = $typed->reduce(fn (string $sum, AccountAdjustment $a) => Decimal::add($sum, (string) $a->amount), '0.00');
            $link = null;
            $matching = $hand->filter(fn (AccountAdjustment $a) => Decimal::compare($signed($a), $amount) === 0);
            if ($typed->isNotEmpty()) {
                if (Decimal::compare($amount, $typedAmount) !== 0 && Decimal::compare($amount, $position) !== 0) {
                    throw ValidationException::withMessages(['openingBalance' => 'An opening balance of KES '.Decimal::format($typedAmount).' was typed by hand on this account'
                        .(Decimal::compare($typedAmount, $position) !== 0 ? ' (KES '.Decimal::format($position).' with the other adjustments typed by hand)' : '')
                        .'. Confirm that amount; nothing more is posted. If the sheet is right instead, add the difference as a debit or credit adjustment first.']);
                }
                // The typed opening balance alone, or it with every hand adjustment (then all of them are it).
                $link = Decimal::compare($amount, $typedAmount) === 0 ? $typed : $hand;
            } elseif ($hand->isNotEmpty() && Decimal::compare($amount, '0') !== 0) {
                if (Decimal::compare($amount, $position) === 0) {
                    $link = $hand;
                } elseif ($matching->count() === 1) {
                    // The sheet's balance typed as one adjustment, beside other charges or corrections.
                    $link = $matching;
                } elseif (! $postOverHandAdjustments) {
                    // Cannot tell whether the sheet's balance is among them: asked, never posted twice or lost.
                    throw ValidationException::withMessages(['openingBalance' => 'This account already has adjustments typed by hand ('
                        .$hand->map(fn (AccountAdjustment $a) => strtolower(str_replace('_', ' ', $a->type)).' KES '.Decimal::format((string) $a->amount))->implode(', ')
                        .'). If one of them is the sheet\'s balance, confirm exactly that amount; if none is, tick "None of these is the opening balance" and confirm again.']);
                }
            }
            if ($link !== null) {
                // Marked as the opening balance they are: reported as such and due at once, like a posted one.
                foreach ($link as $adjustment) {
                    // (Not one dated in a closed month: that month, already with the accountant, stays as it was.)
                    if (app(BillingPeriodService::class)->isClosed($adjustment->adjustment_date)) {
                        continue;
                    }
                    $adjustment->update(['reference' => 'CUTOVER-'.$customer->customer_number] + ($adjustment->type === 'DEBIT_ADJUSTMENT' ? ['type' => 'OPENING_BALANCE'] : []));
                }

                return CutoverEvent::query()->create([
                    'customer_id' => $customer->id, 'type' => CutoverEvent::OPENING_BALANCE,
                    'confirmed_value' => $amount, 'account_adjustment_id' => $link->first()->id,
                    'reason' => trim($reason), 'recorded_by' => $actor->id,
                ]);
            }
            // A debt or a credit put on an inactive account is seen by nobody (and deactivating with either is refused).
            if ($customer->status !== 'ACTIVE' && Decimal::compare($amount, '0') !== 0) {
                throw ValidationException::withMessages(['openingBalance' => $customer->name.' is inactive: reactivate the customer first, or confirm 0 if nothing is owed either way.']);
            }
            if (Decimal::compare($amount, '0') !== 0) {
                $negative = Decimal::compare($amount, '0') < 0;
                $adjustment = $this->adjustments->record(
                    $customer,
                    $negative ? 'CREDIT_ADJUSTMENT' : 'OPENING_BALANCE',
                    $negative ? Decimal::subtract('0', $amount) : $amount,
                    $asOf,
                    $actor,
                    trim($reason),
                    reference: 'CUTOVER-'.$customer->customer_number,
                    operationKey: 'cutover-opening-balance-'.$customer->id,
                );
            }

            return CutoverEvent::query()->create([
                'customer_id' => $customer->id, 'type' => CutoverEvent::OPENING_BALANCE,
                'confirmed_value' => $amount, 'account_adjustment_id' => $adjustment?->id,
                'reason' => trim($reason), 'recorded_by' => $actor->id,
            ]);
        });
    }
}

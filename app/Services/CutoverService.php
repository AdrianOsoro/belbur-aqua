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
    public function confirmOpeningBalance(Customer $customer, string $amount, CarbonInterface $asOf, User $actor, string $reason): CutoverEvent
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

        return DB::transaction(function () use ($customer, $amount, $asOf, $actor, $reason) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            if (CutoverEvent::query()->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_BALANCE)->exists()) {
                throw ValidationException::withMessages(['openingBalance' => 'This customer\'s opening balance is already confirmed. Use an account adjustment for later changes.']);
            }

            $adjustment = null;
            // An opening balance already typed on the adjustment form: confirmed by linking it when the amounts
            // agree (the step could never complete, a second one being refused); otherwise said plainly.
            $typed = AccountAdjustment::query()->where('customer_id', $customer->id)->where('type', 'OPENING_BALANCE')->first();
            if ($typed !== null) {
                // With the hand debits and credits posted since it (the advice to adjust it first then worked).
                $since = AccountAdjustment::query()->where('customer_id', $customer->id)->where('id', '>', $typed->id)->whereNull('category')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'DEBIT_ADJUSTMENT' THEN amount WHEN type = 'CREDIT_ADJUSTMENT' THEN -amount ELSE 0 END), 0) AS net")->value('net');
                $position = Decimal::add((string) $typed->amount, Decimal::normalize((string) $since, 2));
                if (Decimal::compare($position, $amount) !== 0) {
                    throw ValidationException::withMessages(['openingBalance' => 'This account already starts at KES '.Decimal::format($position).' (an opening balance typed by hand'
                        .(Decimal::compare($position, (string) $typed->amount) !== 0 ? ' and adjustments since' : '').'). Confirm KES '.Decimal::format($position).', or adjust the account to the right amount first.']);
                }

                return CutoverEvent::query()->create([
                    'customer_id' => $customer->id, 'type' => CutoverEvent::OPENING_BALANCE,
                    'confirmed_value' => $amount, 'account_adjustment_id' => $typed->id,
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

<?php

namespace App\Services;

use App\Enums\AdjustmentType;
use App\Models\AccountAdjustment;
use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Queries\CutoverChecklist;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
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
    public function verifyOpeningReading(MeterInstallation $installation, string $reading, User $actor, ?string $reason = null, ?string $seen = null, bool $firstVerify = false): CutoverEvent
    {
        try {
            $reading = Decimal::nonNegative($reading, 4);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['openingReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
        }

        return DB::transaction(function () use ($installation, $reading, $actor, $reason, $seen, $firstVerify) {
            $connectionId = MeterInstallation::query()->whereKey($installation->id)->value('connection_id');
            $customer = Customer::query()->whereHas('connections', fn ($query) => $query->whereKey($connectionId))->lockForUpdate()->firstOrFail();
            $actor = Staff::admin($actor);
            $installation = MeterInstallation::query()->lockForUpdate()->findOrFail($installation->id);
            // A replacement meter was fitted by staff with its own starting reading: nothing was imported to verify.
            if (MeterInstallation::query()->where('connection_id', $installation->connection_id)->whereNotNull('removed_at')->exists()) {
                throw ValidationException::withMessages(['openingReading' => 'This meter replaced an earlier one: its starting reading was set when it was fitted, not imported. If it is wrong, correct it on the customer\'s page, under Connections.']);
            }
            // A connection staff added after the import: nothing was imported for it either.
            $imported = MeterInstallation::query()->whereKey($installation->id);
            CutoverChecklist::onlyImportedConnections($imported);
            if (! $imported->exists()) {
                throw ValidationException::withMessages(['openingReading' => 'This connection was added by staff after the import: its starting reading was set when it was added, not imported. If it is wrong, correct it on the customer\'s page, under Connections.']);
            }
            $verified = CutoverEvent::query()->where('meter_installation_id', $installation->id)->where('type', CutoverEvent::OPENING_READING)->lockForUpdate()->first();
            if ($verified !== null) {
                // (Verified from a page that showed it unverified: the other administrator's value was replaced, or
                // the same value was refused as a correction with no reason.)
                if ($firstVerify) {
                    throw ValidationException::withMessages(['openingReading' => 'Another administrator verified this meter\'s opening reading as '.$installation->initial_reading.' meanwhile. Check it, and use Correct if it is wrong.']);
                }
                // (Corrected from a page showing another value: two admins correcting at once, the second silently
                // replaced the first with a value they never saw.)
                if ($seen !== null && Decimal::compare((string) $installation->initial_reading, $seen, 4) !== 0) {
                    throw ValidationException::withMessages(['openingReading' => 'Another administrator corrected this meter\'s opening reading to '.$installation->initial_reading.' meanwhile. Check it, then correct it again if it is still wrong.']);
                }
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
                $installation->update(['initial_reading' => $reading] + self::readToday($installation->initial_reading_on?->toDateString()));
                $verified->update(['previous_value' => $previous, 'confirmed_value' => $reading, 'reason' => trim((string) $reason), 'recorded_by' => $actor->id]);
                ActivityLog::record('corrected', $installation, ['initial_reading' => [$previous, $reading]], 'Verified opening reading corrected: '.trim((string) $reason));

                return $verified;
            }

            $previous = (string) $installation->initial_reading;
            $changed = Decimal::compare($previous, $reading, 4) !== 0;
            // An old opening reading kept as it is: its first bill charges all the water used since, so it takes a
            // reason ("meter checked 14 Nov: unchanged"). A corrected one already needs a reason.
            $date = $installation->initial_reading_on?->toDateString();
            if (! $changed && blank($reason) && CutoverChecklist::readingTooOld($date)) {
                throw ValidationException::withMessages(['openingReading' => (string) CutoverChecklist::readingDateProblem($date)]);
            }
            if ($changed) {
                if ($installation->readings()->exists()) {
                    throw ValidationException::withMessages(['openingReading' => 'Readings are already recorded against this meter, so its opening reading can no longer change. Use Reading Corrections instead.']);
                }
                if (blank($reason)) {
                    throw ValidationException::withMessages(['openingReading' => 'Give a reason for changing the opening reading.']);
                }
                $installation->update(['initial_reading' => $reading] + self::readToday($date));
            }

            return CutoverEvent::query()->create([
                'customer_id' => $customer->id, 'meter_installation_id' => $installation->id,
                'type' => CutoverEvent::OPENING_READING, 'previous_value' => $changed ? $previous : null,
                'confirmed_value' => $reading, 'reason' => filled($reason) ? trim($reason) : null, 'recorded_by' => $actor->id,
            ]);
        });
    }

    /**
     * An old or undated opening reading replaced on the checklist was read for go-live (the latest billed one, or
     * the meter now): dated today, so its first bill starts after today's round. A typo fixed in a recent reading
     * keeps the file's date.
     *
     * @return array{initial_reading_on?: string}
     */
    private static function readToday(?string $date): array
    {
        return $date === null || CutoverChecklist::readingTooOld($date) ? ['initial_reading_on' => BusinessDate::today()->toDateString()] : [];
    }

    /**
     * Confirm a customer's reconciled opening balance once. Positive = the customer owes
     * (OPENING_BALANCE), negative = credit (CREDIT_ADJUSTMENT), zero = nothing owed.
     */
    /**
     * Adjustments typed by hand on the account before its opening balance was confirmed.
     *
     * @return Collection<int, AccountAdjustment>
     */
    public static function handAdjustments(int $customerId): Collection
    {
        // Not an undone debit, nor the Undo / Waive fee credits themselves: an undone debit was offered as the opening
        // balance, and linking it left the account at 0 while the checklist said it was confirmed.
        return AccountAdjustment::query()->where('customer_id', $customerId)->whereNull('category')
            ->whereIn('type', [AdjustmentType::OpeningBalance->value, AdjustmentType::DebitAdjustment->value, AdjustmentType::CreditAdjustment->value])
            ->whereNull('undoes_adjustment_id')->whereNull('waives_service_fee_id')
            ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CUTOVER-%'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('account_adjustments as undone')
                ->whereRaw('undone.undoes_adjustment_id = account_adjustments.id'))
            ->orderBy('id')->get();
    }

    /**
     * Why $amount cannot be confirmed as it stands because of hand adjustments (null when it can): a typed opening
     * balance of another amount, or adjustments that need staff to say which (if any) is the opening balance.
     * Also used by the checklist, so such a customer stays under Needs attention after a reload.
     *
     * @param  Collection<int, AccountAdjustment>  $hand
     */
    public static function handRefusal(Collection $hand, string $amount): ?string
    {
        $typed = $hand->where('type', AdjustmentType::OpeningBalance->value);
        $typedAmount = $typed->reduce(fn (string $sum, AccountAdjustment $a) => Decimal::add($sum, (string) $a->amount), '0.00');
        if ($typed->isNotEmpty()) {
            return Decimal::compare($amount, $typedAmount) === 0 ? null
                : 'An opening balance of KES '.Decimal::format($typedAmount).' was typed by hand on this account. Confirm KES '
                    .Decimal::format($typedAmount).' (it is linked, nothing more is posted), then put any difference on as a debit or credit adjustment.';
        }
        if ($hand->isNotEmpty() && Decimal::compare($amount, '0') !== 0) {
            // (The amount unsigned: the kind says which way. "credit adjustment KES -200.00" read as a double minus.)
            return self::HAND_QUESTION.' ('.$hand->map(fn (AccountAdjustment $a) => strtolower(str_replace('_', ' ', $a->type)).' KES '.Decimal::format((string) $a->amount).' on '.$a->adjustment_date->format('j M'))->implode('; ').').';
        }

        return null;
    }

    /** Start of the refusal that asks which hand adjustment, if any, is the opening balance (the screen offers the choice). */
    public const HAND_QUESTION = 'This account already has adjustments typed by hand. Say whether one of them is the sheet\'s balance';

    public function confirmOpeningBalance(Customer $customer, string $amount, CarbonInterface $asOf, User $actor, string $reason, bool $postOverHandAdjustments = false, ?int $linkAdjustmentId = null): CutoverEvent
    {
        // Cents only (100.005 was rounded quietly).
        if (preg_match('/\.\d{3,}\s*\z/', trim($amount)) === 1) {
            throw ValidationException::withMessages(['openingBalance' => 'Enter the opening balance in shillings and cents (at most 2 decimals).']);
        }
        // The same reading of a typed amount as the screen's (Decimal::fromMoneyInput, signed: minus is credit).
        $amount = Decimal::fromMoneyInput($amount, signed: true)
            ?? throw ValidationException::withMessages(['openingBalance' => 'Enter the opening balance as a plain amount, negative for credit.']);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['openingBalance' => 'Note where this balance was reconciled from.']);
        }
        if (BusinessDate::isLongAgo($asOf)) {
            throw ValidationException::withMessages(['balanceAsOf' => 'The opening balance date '.BusinessDate::LONG_AGO_MESSAGE]);
        }

        return DB::transaction(function () use ($customer, $amount, $asOf, $actor, $reason, $postOverHandAdjustments, $linkAdjustmentId) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $actor = Staff::admin($actor);
            if (CutoverEvent::query()->where('customer_id', $customer->id)->where('type', CutoverEvent::OPENING_BALANCE)->exists()) {
                throw ValidationException::withMessages(['openingBalance' => 'This customer\'s opening balance is already confirmed. Use an account adjustment for later changes.']);
            }

            $adjustment = null;
            // Adjustments already typed by hand. Never guessed: an amount that happened to match the sheet was a
            // tap charge, and the sheet's debt was lost. Linked only when it is plainly the opening balance (one
            // typed as an opening balance, for exactly the confirmed amount), or when staff say which one it is;
            // posted on top only when staff say none of them is; otherwise asked.
            $hand = self::handAdjustments($customer->id);
            $signed = fn (AccountAdjustment $a) => $a->type === AdjustmentType::CreditAdjustment->value ? Decimal::subtract('0', (string) $a->amount) : (string) $a->amount;
            $typed = $hand->where('type', AdjustmentType::OpeningBalance->value);
            $link = null;
            if ($linkAdjustmentId !== null) {
                $chosen = $hand->firstWhere('id', $linkAdjustmentId);
                if ($chosen === null) {
                    throw ValidationException::withMessages(['openingBalance' => 'That adjustment was linked or changed by another administrator meanwhile. Reload and choose again.']);
                }
                if (Decimal::compare($signed($chosen), $amount) !== 0) {
                    throw ValidationException::withMessages(['openingBalance' => 'The adjustment chosen is not KES '.Decimal::format($amount).' on this account. Choose the one typed for the sheet\'s balance.']);
                }
                $link = collect([$chosen]);
            } elseif (($refusal = self::handRefusal($hand, $amount)) !== null && ! ($postOverHandAdjustments && str_starts_with($refusal, self::HAND_QUESTION))) {
                throw ValidationException::withMessages(['openingBalance' => $refusal]);
            } elseif ($typed->isNotEmpty()) {
                $link = $typed; // typed for exactly this amount (handRefusal passed)
            }
            if ($link !== null) {
                // Marked as the opening balance they are: reported as such and due at once, like a posted one.
                foreach ($link as $adjustment) {
                    // (Not one dated in a closed month: that month, already with the accountant, stays as it was.)
                    if (app(BillingPeriodService::class)->isClosed($adjustment->adjustment_date)) {
                        continue;
                    }
                    // (Its own typed reference is kept in the reason, where the statement still shows it.)
                    $adjustment->update(['reference' => 'CUTOVER-'.$customer->customer_number] + ($adjustment->type === AdjustmentType::DebitAdjustment->value ? ['type' => AdjustmentType::OpeningBalance->value] : [])
                        + (filled($adjustment->reference) && ! str_starts_with((string) $adjustment->reference, 'CUTOVER-') ? ['reason' => mb_substr($adjustment->reason, 0, 1000 - mb_strlen(' (ref '.$adjustment->reference.')')).' (ref '.$adjustment->reference.')'] : []));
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
                    $negative ? AdjustmentType::CreditAdjustment->value : AdjustmentType::OpeningBalance->value,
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

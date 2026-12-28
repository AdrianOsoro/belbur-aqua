<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\BillRevision;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\PaymentAllocationAdjustment;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MeterReadingCorrectionService
{
    public function __construct(
        private BillingService $billingService,
        private BillingPeriodService $periods,
        private PaymentService $payments,
    ) {}

    public function correct(
        MeterReading $reading,
        string $correctedValue,
        User $correctedBy,
        string $reason,
        ?string $reviewedValue = null,
    ): MeterReadingCorrection {
        return $this->apply($reading, $correctedValue, $correctedBy, $reason, trueUp: false, reviewedValue: $reviewedValue);
    }

    /**
     * Lower an estimated billing reading to the actual reading that has just been taken, so the
     * estimated bill charges no more than the water really used. Part of recording a reading, so a
     * meter agent may trigger it; it never applies to an actual reading and can only lower the value.
     */
    public function trueUpEstimate(MeterReading $estimated, string $actualValue, User $recordedBy): MeterReadingCorrection
    {
        return $this->apply($estimated, $actualValue, $recordedBy,
            'Estimate trued up: the actual reading ('.$actualValue.') is lower than this estimated reading.', trueUp: true);
    }

    /**
     * The meter was read after all, for a month already billed on an estimate: the actual reading takes the
     * estimate's place (up or down) and the bill is recalculated. Part of recording a reading, so a meter agent
     * may do it; refused once a later month is billed or the month is closed (the next reading trues it up then).
     */
    public function replaceEstimate(MeterReading $estimated, string $actualValue, User $recordedBy, CarbonInterface $readingDate, ?string $photoPath = null): void
    {
        DB::transaction(function () use ($estimated, $actualValue, $recordedBy, $readingDate, $photoPath) {
            $estimated = MeterReading::query()->lockForUpdate()->findOrFail($estimated->id);
            if (! $estimated->is_estimated) {
                throw ValidationException::withMessages(['currentReading' => 'This month already has an actual reading. Use Reading Corrections to change it.']);
            }
            // The same guards whether or not the value changes: a closed month or one followed by a billed month is
            // left alone (an equal reading used to flip the mark and the date with no record).
            if ($this->adjacentBillingReading($estimated, false) !== null) {
                throw ValidationException::withMessages(['currentReading' => 'A later month is already billed after this estimate: record this reading for the next month instead, and the estimate is trued up then.']);
            }
            if ($this->periods->isClosed($estimated->billing_period)) {
                throw ValidationException::withMessages(['currentReading' => $estimated->billing_period->format('F Y').' is closed, so its estimated bill cannot be replaced. Record this reading for the next month: the estimate is trued up then.']);
            }
            try {
                if (Decimal::compare(Decimal::nonNegative($actualValue, 4), (string) $estimated->reading_value, 4) !== 0) {
                    $this->apply($estimated, $actualValue, $recordedBy, 'Actual reading taken for a month billed on an estimate ('.$estimated->reading_value.').', trueUp: false, replacesEstimate: true);
                } else {
                    ActivityLog::record('estimate confirmed', $estimated, [], 'Actual reading for '.$estimated->billing_period->format('F Y').' equals the estimate ('.$estimated->reading_value.').');
                }
            } catch (ValidationException $exception) {
                // Shown on the reading form, worded for a reading (the correction's own field is not on that form).
                $why = (string) collect($exception->errors())->flatten()->first();
                throw ValidationException::withMessages(['currentReading' => str_replace(['Corrected reading', 'corrected reading'], ['This reading', 'this reading'], $why)]);
            }
            $estimated->refresh()->update(['is_estimated' => false, 'estimate_basis' => null, 'reading_date' => $readingDate->toDateString(), 'recorded_by' => $recordedBy->id]
                + ($photoPath !== null ? ['photo_path' => $photoPath] : []));
        });
    }

    private function apply(
        MeterReading $reading,
        string $correctedValue,
        User $correctedBy,
        string $reason,
        bool $trueUp,
        bool $replacesEstimate = false,
        ?string $reviewedValue = null,
    ): MeterReadingCorrection {
        try {
            $newValue = Decimal::nonNegative($correctedValue, 4);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['correctedValue' => 'Enter a valid non-negative corrected reading below 100,000,000.']);
        }
        if (blank(trim($reason))) {
            throw ValidationException::withMessages(['reason' => 'A correction reason is required.']);
        }

        return DB::transaction(function () use ($reading, $newValue, $correctedBy, $reason, $trueUp, $replacesEstimate, $reviewedValue) {
            // Use the same customer-first protocol as recording and payment allocation.
            $storedReading = MeterReading::query()->findOrFail($reading->id);
            $storedInstallation = MeterInstallation::query()->findOrFail($storedReading->meter_installation_id);
            $storedConnection = Connection::query()->findOrFail($storedInstallation->connection_id);
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            $correctedBy = $trueUp || $replacesEstimate ? Staff::readingRecorder($correctedBy) : Staff::admin($correctedBy);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            $reading = MeterReading::query()->whereKey($storedReading->id)->lockForUpdate()->firstOrFail();
            if ($connection->customer_id !== $customer->id
                || $installation->connection_id !== $connection->id
                || $reading->meter_installation_id !== $installation->id) {
                throw ValidationException::withMessages(['correctedValue' => 'Meter reading ownership changed while correcting the reading. Please retry.']);
            }
            if ($installation->removed_at !== null) {
                if ($installation->final_reading === null) {
                    throw ValidationException::withMessages(['correctedValue' => 'This retired meter has no recorded final reading. Contact billing support to reconcile the retirement record before correcting any readings.']);
                }
                // (Not the final reading of a connection closed or handed over: that one can be raised too, see below.)
                $isClosedFinal = $connection->status === 'CLOSED'
                    && ! MeterInstallation::query()->where('connection_id', $installation->connection_id)->where('installed_at', '>', $installation->installed_at)->exists()
                    && Decimal::compare((string) $reading->reading_value, (string) $installation->final_reading, 4) === 0
                    && ! MeterReading::query()->where('meter_installation_id', $installation->id)->where('reading_purpose', 'BILLING')->where('billing_period', '>', $reading->billing_period)->exists();
                if (! $isClosedFinal && Decimal::compare($newValue, (string) $installation->final_reading, 4) > 0) {
                    throw ValidationException::withMessages(['correctedValue' => 'Corrected reading cannot be higher than the retired meter final reading ('.$installation->final_reading.'). The retirement final reading cannot be changed.']);
                }
            }

            $oldValue = (string) $reading->reading_value;
            // The value the administrator reviewed, checked under the lock: two admins confirming at once were both
            // told it worked, and the slower one's correction silently replaced the other's.
            if ($reviewedValue !== null && $reviewedValue !== '' && Decimal::compare($oldValue, $reviewedValue, 4) !== 0) {
                throw ValidationException::withMessages(['correctedValue' => 'Someone else corrected this reading to '.Decimal::format($oldValue, 4).' meanwhile. Nothing was changed: review it again.']);
            }
            if ($trueUp && (! $reading->is_estimated || Decimal::compare($newValue, $oldValue, 4) >= 0)) {
                throw ValidationException::withMessages(['correctedValue' => 'Only an estimated reading can be trued up, and only downwards.']);
            }
            if (Decimal::compare($newValue, $oldValue, 4) === 0) {
                throw ValidationException::withMessages(['correctedValue' => 'Corrected reading must be different from the current reading.']);
            }
            if ($replacesEstimate && (! $reading->is_estimated || $this->adjacentBillingReading($reading, false) !== null)) {
                throw ValidationException::withMessages(['currentReading' => 'A later month is already billed after this estimate: record this reading for the next month instead, and the estimate is trued up then.']);
            }

            $purpose = $reading->reading_purpose ?? 'BILLING';
            if ($purpose === 'MONITORING') {
                if ($reading->bill()->exists()) {
                    throw ValidationException::withMessages(['correctedValue' => 'A monitoring reading must not have a bill. Resolve the linked bill before correcting it.']);
                }
                if (Decimal::compare($newValue, (string) $installation->initial_reading, 4) < 0) {
                    throw ValidationException::withMessages(['correctedValue' => 'Monitoring reading cannot be lower than the meter initial reading.']);
                }
                $correction = $this->recordCorrection($reading, $oldValue, $newValue, $correctedBy, $reason);
                $reading->update(['reading_value' => $newValue]);

                return $correction;
            }
            if ($purpose !== 'BILLING') {
                throw ValidationException::withMessages(['correctedValue' => 'Unsupported reading purpose.']);
            }

            $previousReading = $this->adjacentBillingReading($reading, true);
            $nextReading = $this->adjacentBillingReading($reading, false);
            // The final reading of a connection closed or handed over (not of a meter replaced on a live
            // connection) can be corrected: a mistyped final bill had no way back. The meter's final reading moves
            // with it, and on a handover so does the new owner's starting reading, while nothing is billed from it.
            $successor = null;
            if ($installation->removed_at !== null && ! $nextReading) {
                $closedFinal = Connection::query()->whereKey($installation->connection_id)->value('status') === 'CLOSED'
                    && ! MeterInstallation::query()->where('connection_id', $installation->connection_id)->where('installed_at', '>', $installation->installed_at)->exists()
                    && Decimal::compare((string) $reading->reading_value, (string) $installation->final_reading, 4) === 0;
                if (! $closedFinal) {
                    throw ValidationException::withMessages(['correctedValue' => 'The latest billing reading on a replaced meter cannot be changed: it is the replacement\'s final reading ('.$installation->final_reading.'), which the new meter\'s starting point depends on.']);
                }
                $successor = MeterInstallation::query()->where('meter_id', $installation->meter_id)->where('connection_id', '!=', $installation->connection_id)
                    ->whereDate('installed_at', $installation->removed_at->toDateString())->where('initial_reading', $installation->final_reading)->lockForUpdate()->first();
                // A successor already handed on or closed in turn: its own final reading (and the next one's start)
                // would no longer match, and the same water was billed twice.
                if ($successor !== null && $successor->removed_at !== null) {
                    throw ValidationException::withMessages(['correctedValue' => 'The connection this meter was handed over to has itself been closed or handed over since. Correct the bills by account adjustments instead.']);
                }
                // The same meter fitted elsewhere later at another reading: not raised past where it was refitted.
                $refittedAt = MeterInstallation::query()->where('meter_id', $installation->meter_id)->where('id', '!=', $installation->id)->where('id', '!=', $successor === null ? 0 : $successor->id)
                    ->where('installed_at', '>=', $installation->removed_at->toDateString())->min('initial_reading');
                if ($refittedAt !== null && Decimal::compare($newValue, (string) $refittedAt, 4) > 0) {
                    throw ValidationException::withMessages(['correctedValue' => 'This meter was fitted again elsewhere at '.Decimal::format((string) $refittedAt, 4).': the final reading here cannot be higher than that.']);
                }
                if ($successor !== null && $successor->readings()->where('reading_purpose', 'BILLING')->exists()) {
                    throw ValidationException::withMessages(['correctedValue' => 'The new owner has already been read or billed from this final reading. Correct their first reading instead, or ask for help: both bills depend on it.']);
                }
            }
            $previousValue = (string) ($previousReading->reading_value ?? $installation->initial_reading);
            if (Decimal::compare($newValue, $previousValue, 4) < 0) {
                throw ValidationException::withMessages(['correctedValue' => 'Corrected reading cannot be lower than the previous reading.']);
            }
            if ($nextReading && Decimal::compare($newValue, (string) $nextReading->reading_value, 4) > 0) {
                throw ValidationException::withMessages(['correctedValue' => 'Corrected reading cannot be higher than the next reading.']);
            }

            $readingIds = [$reading->id];
            if ($nextReading) {
                $readingIds[] = $nextReading->id;
            }
            $bills = Bill::query()->whereIn('meter_reading_id', $readingIds)->orderBy('id')->lockForUpdate()->get()->keyBy('meter_reading_id');
            $bill = $bills->get($reading->id);
            if (! $bill) {
                throw ValidationException::withMessages(['correctedValue' => 'This billing reading has no bill to recalculate.']);
            }
            $nextBill = $nextReading ? $bills->get($nextReading->id) : null;
            if ($nextReading && ! $nextBill) {
                throw ValidationException::withMessages(['correctedValue' => 'The following billing reading has no bill. Resolve it before correcting this reading.']);
            }

            foreach ($bills as $affectedBill) {
                if ($affectedBill->connection_id !== $connection->id) {
                    throw ValidationException::withMessages(['correctedValue' => 'Bill ownership does not match the corrected reading.']);
                }
                // A correction recalculates this bill and the next one; both months must be open. The one exception
                // is lowering an estimate to the actual reading that has just been taken: estimates are billed on
                // that promise, and refusing it left the agent unable to save the reading at all.
                if (! ($trueUp && $this->periods->isClosed($affectedBill->billing_period))) {
                    $this->periods->assertOpen($affectedBill->billing_period, 'correctedValue');
                } else {
                    ActivityLog::record('estimate trued up', $affectedBill, [],
                        'Estimated bill '.$affectedBill->bill_number.' in the closed month '.$affectedBill->billing_period->format('F Y').' lowered to the actual reading taken since.');
                }
            }

            $correction = $this->recordCorrection($reading, $oldValue, $newValue, $correctedBy, $reason);
            // An administrator's correction of an estimate records the real value: it is no longer an estimate
            // (it counts toward averages, and a later low reading must not silently lower it). The automatic
            // true-up by the next actual reading keeps the mark.
            $reading->update(['reading_value' => $newValue] + (! $trueUp && $reading->is_estimated ? ['is_estimated' => false, 'estimate_basis' => null] : []));
            $this->reviseBill($bill, $previousValue, $newValue, $correction, $correctedBy, $reason);
            if ($nextBill) {
                $this->reviseBill($nextBill, $newValue, (string) $nextReading->reading_value, $correction, $correctedBy, $reason);
            }
            foreach ($nextBill !== null ? [$bill, $nextBill] : [$bill] as $corrected) {
                app(EarlyPaymentDiscounts::class)->followCorrection($corrected, $correctedBy);
            }
            // A lowered bill frees part of a payment, and a raised bill may now be covered by credit the
            // customer already has: settle the account the same way a new payment or bill does.
            // The customer lock taken above keeps this inside the customer-first locking protocol.
            $this->payments->applyCustomerCredit($customer);
            $this->textCorrection($nextBill !== null ? [$bill, $nextBill] : [$bill], $correction);
            foreach ($nextBill !== null ? [$bill, $nextBill] : [$bill] as $corrected) {
                app(CustomerNotifications::class)->leakCorrected($corrected);
            }
            if ($installation->removed_at !== null && ! $nextReading) {
                $installation->update(['final_reading' => $newValue]);
                $successor?->update(['initial_reading' => $newValue]);
            }

            return $correction;
        });
    }

    private function recordCorrection(MeterReading $reading, string $oldValue, string $newValue, User $actor, string $reason): MeterReadingCorrection
    {
        return MeterReadingCorrection::create([
            'meter_reading_id' => $reading->id,
            'previous_value' => $oldValue,
            'corrected_value' => $newValue,
            'reason' => trim($reason),
            'corrected_by' => $actor->id,
        ]);
    }

    private function reviseBill(Bill $bill, string $previous, string $current, MeterReadingCorrection $correction, User $actor, string $reason): void
    {
        $before = $this->snapshot($bill);
        $tariff = TariffSchedule::query()->findOrFail($bill->tariff_schedule_id);
        $result = $this->billingService->calculateForTariff($tariff, $previous, $current, self::monthlyStandingFee($bill), (int) ($bill->months_covered ?? 1));
        // A bill raised by a correction gets a fresh due date for the customer to pay the new amount: it kept the
        // old one, so a paid-up customer became overdue (and due for a disconnection warning) the same day, for
        // money never billed before. A bill must never be overdue on the day it is made.
        // Only for a bill that had been paid in full: one already overdue keeps its date (a KES 1.75 correction
        // used to restart 58 days of arrears and take the customer off the disconnection list).
        // Or for an increase big enough to be disconnected for (KES 518 raised to 9,954 on a part-paid overdue bill
        // was "more than 30 days overdue" the day it was first billed).
        $increase = Decimal::subtract((string) $result['total_charges'], (string) $before['total_charges']);
        if (Decimal::compare($increase, '0') > 0 && ($before['status'] === 'PAID'
            || Decimal::compare($increase, (string) config('billing.collections.disconnect_min_arrears', '1000.00')) >= 0)) {
            $fresh = BusinessDate::today()->addDays((int) $tariff->due_days)->toDateString();
            if ($fresh > $bill->due_date->toDateString()) {
                $result['due_date'] = $fresh;
            }
        }
        // A corrected bill offers the discount on its new water charge, by its original date (none if it had none).
        if ($bill->early_discount_by === null) {
            $result['early_discount_amount'] = null;
        }
        $bill->update($result);

        // Release excess allocations newest first, preserving payment values and allocation identities.
        $allocations = $bill->paymentAllocations()->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->get();
        $allocated = '0.00';
        foreach ($allocations as $allocation) {
            $allocated = Decimal::add($allocated, (string) $allocation->amount);
        }
        $excess = Decimal::subtract($allocated, (string) $bill->total_charges);
        if (Decimal::compare($excess, '0') > 0) {
            foreach ($allocations as $allocation) {
                if (Decimal::compare($excess, '0') <= 0) {
                    break;
                }
                $oldAmount = (string) $allocation->amount;
                $released = Decimal::compare($oldAmount, $excess) < 0 ? $oldAmount : $excess;
                if (Decimal::compare($released, '0') === 0) {
                    continue;
                }
                $newAmount = Decimal::subtract($oldAmount, $released);
                PaymentAllocationAdjustment::create([
                    'payment_allocation_id' => $allocation->id,
                    'previous_amount' => $oldAmount,
                    'new_amount' => $newAmount,
                    'reason' => 'Payment allocation reduced because meter reading was corrected from '.$correction->previous_value.' to '.$correction->corrected_value.'. Bill '.$bill->bill_number.'. '.trim($reason),
                    'adjusted_by' => $actor->id,
                ]);
                $allocation->update(['amount' => $newAmount]);
                $excess = Decimal::subtract($excess, $released);
            }
            if (Decimal::compare($excess, '0') > 0) {
                throw ValidationException::withMessages(['correctedValue' => 'Unable to reconcile payment allocations with the corrected bill.']);
            }
        }
        $finalAllocated = (string) $bill->paymentAllocations()->sum('amount');
        $status = Decimal::compare($finalAllocated, (string) $bill->total_charges) >= 0
            ? 'PAID'
            : (Decimal::compare($finalAllocated, '0') > 0 ? BillStatus::PartiallyPaid->value : BillStatus::Unpaid->value);
        $bill->update(['status' => $status]);
        BillRevision::create([
            'bill_id' => $bill->id,
            'meter_reading_correction_id' => $correction->id,
            'before' => $before,
            'after' => $this->snapshot($bill),
        ]);
        // A bill text still waiting for approval shows the corrected bill straight away. A hand-edited one is
        // rebuilt too (its figures are wrong now) and says so, rather than going out with the old amounts.
        // Paused or failed ones too: they are sent later, and an edited one would go out with the old amounts.
        SmsMessage::query()->where('kind', 'bill_issued')->whereIn('status', [SmsMessage::HELD, SmsMessage::PAUSED, SmsMessage::FAILED])
            ->where('subject', 'bill:'.$bill->id)->get()
            ->each(fn (SmsMessage $message) => $message->update([
                'body' => Messenger::plain(app(CustomerNotifications::class)->billBody($bill->fresh())),
                'edited_at' => null,
                'error' => $message->edited_at !== null ? 'Your edited wording was replaced because the reading was corrected. Edit it again if needed.' : $message->error,
            ]));
    }

    /**
     * After the whole correction (both bills revised, credit re-applied): one text with the corrected figures,
     * for the latest bill it changed, when a text for these bills already went out. Not when that latest bill's
     * own text is still waiting (it was rebuilt above and shows the right total), and not for a text only logged
     * before texts went live (the customer never got it).
     *
     * @param  list<Bill>  $bills
     */
    private function textCorrection(array $bills, MeterReadingCorrection $correction): void
    {
        $latest = collect($bills)->sortBy(fn (Bill $bill) => $bill->billing_period->toDateString())->last();
        $subjects = array_map(fn (Bill $bill) => 'bill:'.$bill->id, $bills);
        // The bill text, or an overdue reminder for the bill: either put the old figure in front of the customer
        // (a reminder said KES 14,475 was owed on a bill then corrected to 1,670.58, and nothing followed).
        $texts = SmsMessage::query()->whereIn('kind', ['bill_issued', 'overdue_reminder'])->whereIn('subject', $subjects);
        // The bill text still waiting goes out with the corrected figures: nothing more, unless a reminder already
        // reached the customer or the text can no longer go (its due date passed, so it is dropped unsent).
        $waiting = $latest !== null && SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$latest->id)
            ->whereIn('status', [SmsMessage::HELD, SmsMessage::PAUSED, SmsMessage::FAILED])->exists();
        $stillGoes = $waiting && ! $latest->due_date->lt(BusinessDate::today())
            && ! SmsMessage::query()->where('kind', 'overdue_reminder')->where('subject', 'bill:'.$latest->id)->whereNotIn('status', [SmsMessage::HELD, SmsMessage::SKIPPED, SmsMessage::FAILED])->exists();
        if ($latest === null || $stillGoes) {
            return;
        }
        $reached = [SmsMessage::QUEUED, SmsMessage::SENDING, SmsMessage::SENT, SmsMessage::UNCONFIRMED, SmsMessage::DELIVERED];
        if (! Messenger::isLive()) {
            $reached[] = SmsMessage::LOGGED; // before go-live the log shows what customers would have been sent
        }
        // For the latest changed bill whose text reached the customer (a later one's text may have been skipped).
        $target = collect($bills)->sortByDesc(fn (Bill $bill) => $bill->billing_period->toDateString())
            ->first(fn (Bill $bill) => (clone $texts)->where('subject', 'bill:'.$bill->id)->whereIn('status', $reached)->exists());
        if ($target !== null) {
            app(CustomerNotifications::class)->billCorrected($target->fresh() ?? $target, $correction->id);
        }
    }

    /** The bill's standing fee for one month (a bill covering several months charged one per month). */
    private static function monthlyStandingFee(Bill $bill): string
    {
        $months = max(1, (int) ($bill->months_covered ?? 1));

        return $months === 1 ? (string) $bill->standing_fee : Decimal::normalize(bcdiv((string) $bill->standing_fee, (string) $months, 4), 2);
    }

    /** @return array{bill_number: string, tariff_schedule_id: int, billing_period: CarbonInterface, previous_reading: numeric-string, current_reading: numeric-string, consumption: numeric-string, rate_per_m3: numeric-string, consumption_charge: numeric-string, standing_fee: numeric-string, total_charges: numeric-string, due_date: CarbonInterface, status: string} */
    private function snapshot(Bill $bill): array
    {
        return $bill->only(['bill_number', 'tariff_schedule_id', 'billing_period', 'previous_reading', 'current_reading', 'consumption', 'rate_per_m3', 'consumption_charge', 'standing_fee', 'minimum_top_up', 'water_bands', 'levies', 'levies_total', 'early_discount_amount', 'total_charges', 'due_date', 'status']);
    }

    /**
     * What a correction would do to the bills, without changing anything: this reading's bill and the
     * next month's, each before and after, using the same baselines and tariff calculation as apply().
     * Empty for a monitoring reading or a value the correction would refuse (apply() explains why).
     *
     * @return list<array{bill_id: int, bill_number: string, month: string, before: string, after: string}>
     */
    public function previewBills(MeterReading $reading, string $correctedValue): array
    {
        if (($reading->reading_purpose ?? 'BILLING') !== 'BILLING' || ! is_numeric($correctedValue)) {
            return [];
        }
        try {
            $newValue = Decimal::nonNegative($correctedValue, 4);
            $installation = MeterInstallation::query()->findOrFail($reading->meter_installation_id);
            $previous = $this->neighbour($reading, previous: true);
            $next = $this->neighbour($reading, previous: false);
            $bills = Bill::query()->whereIn('meter_reading_id', array_filter([$reading->id, $next?->id]))->get()->keyBy('meter_reading_id');
            $changes = [];
            if ($bill = $bills->get($reading->id)) {
                $changes[] = $this->billChange($bill, (string) ($previous->reading_value ?? $installation->initial_reading), $newValue);
            }
            if ($next && ($nextBill = $bills->get($next->id))) {
                $changes[] = $this->billChange($nextBill, $newValue, (string) $next->reading_value);
            }

            return $changes;
        } catch (ValidationException|InvalidArgumentException) {
            return [];
        }
    }

    /** @return array{bill_id: int, bill_number: string, month: string, before: string, after: string} */
    private function billChange(Bill $bill, string $previous, string $current): array
    {
        $tariff = TariffSchedule::query()->findOrFail($bill->tariff_schedule_id);

        return [
            'bill_id' => (int) $bill->id,
            'bill_number' => (string) $bill->bill_number,
            'month' => $bill->billing_period->format('F Y'),
            'before' => (string) $bill->total_charges,
            'after' => $this->billingService->calculateForTariff($tariff, $previous, $current, self::monthlyStandingFee($bill), (int) ($bill->months_covered ?? 1))['total_charges'],
        ];
    }

    /** The billing reading before or after this one on the same meter, read without locking (previews only). */
    private function neighbour(MeterReading $reading, bool $previous): ?MeterReading
    {
        return MeterReading::query()->where('meter_installation_id', $reading->meter_installation_id)
            ->where('reading_purpose', 'BILLING')
            ->where('billing_period', $previous ? '<' : '>', $reading->billing_period->toDateString())
            ->orderBy('billing_period', $previous ? 'desc' : 'asc')->first();
    }

    private function adjacentBillingReading(MeterReading $reading, bool $previous): ?MeterReading
    {
        return MeterReading::query()->where('meter_installation_id', $reading->meter_installation_id)
            ->where('reading_purpose', 'BILLING')
            ->where('billing_period', $previous ? '<' : '>', $reading->billing_period->toDateString())
            ->orderBy('billing_period', $previous ? 'desc' : 'asc')->lockForUpdate()->first();
    }
}

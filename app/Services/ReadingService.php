<?php

namespace App\Services;

use App\Enums\BillStatus;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\ReadingRound;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ReadingService
{
    public function __construct(
        private BillingService $billingService,
        private MeterReadingCorrectionService $corrections,
    ) {}

    public function record(
        MeterInstallation $installation,
        CarbonInterface $billingPeriod,
        CarbonInterface $readingDate,
        string $readingValue,
        User $recordedBy,
        ?string $notes = null,
        string $readingPurpose = 'BILLING',
        ?int $confirmedSameDayReadingId = null,
        ?string $operationalContext = null,
        ?int $expectedConnectionId = null,
        ?string $photoPath = null,
        ?string $estimateBasis = null,
    ): ?Bill {
        if (BusinessDate::isFuture($readingDate)) {
            throw ValidationException::withMessages(['readingDate' => 'The actual reading date cannot be in the future.']);
        }
        if ($billingPeriod->copy()->startOfMonth()->toDateString() > BusinessDate::today()->startOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['billingPeriod' => 'The billing month cannot be in the future.']);
        }
        $billingPeriod = ($readingPurpose === 'MONITORING' ? $readingDate : $billingPeriod)->copy()->startOfMonth();

        return DB::transaction(function () use ($installation, $billingPeriod, $readingDate, $readingValue, $recordedBy, $notes, $readingPurpose, $confirmedSameDayReadingId, $operationalContext, $expectedConnectionId, $photoPath, $estimateBasis) {
            // All financial writers acquire the customer lock before subordinate locks.
            $storedInstallation = MeterInstallation::query()->whereKey($installation->id)->firstOrFail();
            $storedConnection = Connection::query()->whereKey($storedInstallation->connection_id)->firstOrFail();
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();

            if ($connection->customer_id !== $customer->id || $installation->connection_id !== $connection->id
                || ($expectedConnectionId !== null && $connection->id !== $expectedConnectionId)) {
                throw ValidationException::withMessages(['currentReading' => 'Meter ownership changed while recording the reading. Please retry.']);
            }

            $recordedBy = $estimateBasis !== null ? Staff::admin($recordedBy) : Staff::readingRecorder($recordedBy);
            if ($estimateBasis !== null && $readingPurpose !== 'BILLING') {
                throw ValidationException::withMessages(['readingPurpose' => 'Only a billing reading can be estimated.']);
            }
            if (! in_array($readingPurpose, ['BILLING', 'MONITORING'], true)) {
                throw ValidationException::withMessages(['readingPurpose' => 'Choose a valid reading purpose.']);
            }
            if ($operationalContext !== null && (
                ! in_array($operationalContext, ['FINAL', 'VERIFICATION', 'INVESTIGATION'], true)
                || $readingPurpose !== 'MONITORING'
                || ! Staff::permits($recordedBy, 'manage')
                || trim($notes ?? '') === ''
            )) {
                throw ValidationException::withMessages(['operationalContext' => 'Operational readings require an administrator, Monitoring purpose, a valid context and a reason.']);
            }
            // Water used before a disconnection is billed: an administrator may record a billing reading for a
            // disconnected connection for any month up to the one it was disconnected in (a final bill).
            $finalBill = $connection->status === 'DISCONNECTED' && $readingPurpose === 'BILLING' && Staff::permits($recordedBy, 'manage')
                && ($disconnectedOn = $connection->statusEvents()->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('effective_date')) !== null
                && CarbonImmutable::parse((string) $disconnectedOn)->startOfMonth()->greaterThanOrEqualTo(CarbonImmutable::parse($billingPeriod->toDateString())->startOfMonth())
                && CarbonImmutable::parse((string) $disconnectedOn)->greaterThan(CarbonImmutable::parse($billingPeriod->toDateString())->startOfMonth());
            if ($connection->status !== 'ACTIVE' && ! $finalBill && ($readingPurpose !== 'MONITORING' || $operationalContext === null)) {
                // In plain words, and on the reading itself (the agent's form has no purpose field, and saved nothing
                // with no message).
                $why = $connection->status === 'CLOSED' ? 'This connection was closed by the office: it no longer needs a reading.'
                    : 'This connection is '.strtolower((string) $connection->status).': only an administrator can record a check reading for it, with a reason.';
                throw ValidationException::withMessages(['readingPurpose' => $why, 'currentReading' => $why]);
            }
            if ($readingPurpose === 'BILLING' && $this->billingService->disconnectedAllMonth($connection, $billingPeriod)) {
                throw ValidationException::withMessages(['billingPeriod' => 'This connection was disconnected for the whole of '.$billingPeriod->format('F Y').': there is no water or standing fee to bill for it.']);
            }
            if ($installation->removed_at !== null) {
                throw ValidationException::withMessages(['currentReading' => 'The selected meter has been retired or replaced. Reselect the connection and enter the reading for that meter.']);
            }
            try {
                $readingValue = Decimal::nonNegative($readingValue, 4);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['currentReading' => 'Enter a valid non-negative meter reading below 100,000,000.']);
            }
            if ($readingDate->toDateString() < $installation->installed_at->toDateString()) {
                throw ValidationException::withMessages(['readingDate' => 'The reading date cannot be before the meter installation date.']);
            }
            // Billing starts with the connection's own first month: after a change of owner the new owner's
            // connection starts the next month (the outgoing owner's final bill covers the month of the change).
            if ($readingPurpose === 'BILLING' && $connection->connected_at !== null && $billingPeriod->format('Y-m') < CarbonImmutable::parse((string) $connection->connected_at)->format('Y-m')) {
                throw ValidationException::withMessages(['billingPeriod' => 'Billing for this connection starts in '.CarbonImmutable::parse((string) $connection->connected_at)->format('F Y').': '.$billingPeriod->format('F Y').' is billed to the previous owner.']);
            }
            if ($readingPurpose === 'BILLING' && $billingPeriod->format('Y-m') < $installation->installed_at->format('Y-m')) {
                // (After a replacement the earlier month is not settled: the new meter's first reading bills it. "Nothing
                // to bill" made it look settled, against what the estimate screen said.)
                $replaced = MeterInstallation::query()->where('connection_id', $installation->connection_id)->whereNotNull('removed_at')->exists();
                // (A month already billed on the old meter is settled: "billed with its first reading" said otherwise.)
                if (Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', $billingPeriod->toDateString())->where('status', '<>', BillStatus::Void->value)->exists()) {
                    throw ValidationException::withMessages(['billingPeriod' => $billingPeriod->format('F Y').' is already billed (on the earlier meter).']);
                }
                throw ValidationException::withMessages(['billingPeriod' => $replaced
                    ? 'The meter fitted now went on in '.$installation->installed_at->format('F Y').': '.$billingPeriod->format('F Y').' is billed with its first reading.'
                    : 'This meter was installed in '.$installation->installed_at->format('F Y').': there is nothing to bill for '.$billingPeriod->format('F Y').'.']);
            }
            // An imported connection's first bill is for the round its starting reading was imported in, at the
            // earliest: that reading (and the opening arrears) already counts the water before it. A first reading for
            // an earlier month billed those months again, with a standing fee for each one in between.
            if ($readingPurpose === 'BILLING' && $installation->created_at !== null
                && DB::table('customer_import_results')->where('connection_id', $connection->id)->exists()
                && ! MeterReading::query()->where('reading_purpose', 'BILLING')->whereIn('meter_installation_id', MeterInstallation::query()->where('connection_id', $connection->id)->select('id'))->exists()) {
                // (From the connection's first meter, as the missing list counts it: a replacement's own date said November
                // for a connection imported in October's round. And by the reading day only, not whether a month was
                // closed since, which changed the answer and put this refusal in place of the closed-month one.)
                $first = MeterInstallation::query()->where('connection_id', $connection->id)->orderBy('created_at')->orderBy('id')->first(['created_at', 'initial_reading_on']);
                // Dated in the import file: that reading is its round's (2 November's is October's, billed in the
                // sheet), so the first bill is for the round after. Undated: the round it was imported in, at the earliest.
                if ($first?->initial_reading_on !== null) {
                    $readOn = $first->initial_reading_on;
                    $firstRound = ReadingRound::roundOf($readOn)->addMonth();
                    if ($billingPeriod->format('Y-m') < $firstRound->format('Y-m')) {
                        throw ValidationException::withMessages(['billingPeriod' => 'This meter\'s opening reading, read '.$readOn->format('j M Y').', is '.ReadingRound::roundOf($readOn)->format('F Y').'\'s (billed before go-live): its first bill is for '.$firstRound->format('F Y').' or later, not '.$billingPeriod->format('F Y').'.']);
                    }
                } else {
                    $imported = CarbonImmutable::parse((string) $first?->created_at)->timezone(BusinessDate::timezone());
                    $firstRound = ReadingRound::roundOf($imported);
                    if ($billingPeriod->format('Y-m') < $firstRound->format('Y-m')) {
                        throw ValidationException::withMessages(['billingPeriod' => 'This meter\'s starting reading was entered for '.$firstRound->format('F Y').': its first bill is for that month or later, not '.$billingPeriod->format('F Y').'.']);
                    }
                }
            }
            // A month's reading is taken in that month or later (a late reading), never before it starts.
            if ($readingPurpose === 'BILLING' && $readingDate->toDateString() < $billingPeriod->copy()->startOfMonth()->toDateString()) {
                throw ValidationException::withMessages(['readingDate' => 'The date read cannot be before '.$billingPeriod->format('F Y').' starts.']);
            }

            // Months are read in order on the dial: checked before the estimate-replacing path too (it skipped it).
            $earlier = $installation->readings()->where('reading_purpose', 'BILLING')->where('billing_period', '<', $billingPeriod->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->first(['reading_date', 'billing_period']);
            if ($readingPurpose === 'BILLING' && $earlier !== null && $readingDate->toDateString() < $earlier->reading_date->toDateString()) {
                throw ValidationException::withMessages(['readingDate' => $earlier->billing_period->format('F Y').'\'s reading was taken on '.$earlier->reading_date->format('j M Y').': this one cannot be dated before it.']);
            }
            // The meter was read after all for a month billed on an estimate (the gate was open on a second visit):
            // the actual reading replaces the estimate. It used to be refused as "already has a billing reading".
            if ($readingPurpose === 'BILLING' && $estimateBasis === null
                && ($estimate = $installation->readings()->where('reading_purpose', 'BILLING')->whereDate('billing_period', $billingPeriod->toDateString())
                    ->where('is_estimated', true)->first()) !== null) {
                // Earlier months estimated too (two estimates in a row): lowered first, as on the normal path.
                $this->trueUpEstimates($installation, $billingPeriod, $readingValue, $recordedBy);
                $this->corrections->replaceEstimate($estimate, $readingValue, $recordedBy, $readingDate, $photoPath);

                return Bill::query()->where('meter_reading_id', $estimate->id)->first();
            }
            if ($readingPurpose === 'BILLING' && (
                Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', $billingPeriod->toDateString())->exists()
                || $installation->readings()->where('reading_purpose', 'BILLING')->whereDate('billing_period', $billingPeriod->toDateString())->exists()
            )) {
                // A meter agent has neither option: say what to do instead.
                throw ValidationException::withMessages(['billingPeriod' => Staff::permits($recordedBy, 'manage')
                    ? 'This month already has a billing reading or bill. Save it as "Check only (no bill)", or use Reading Corrections to amend the existing billing reading.'
                    : $billingPeriod->format('F Y').' is already read for this meter. Nothing was saved: go on to the next meter, and tell the office if your number is different.']);
            }

            if ($readingPurpose === 'BILLING' && $estimateBasis === null) {
                $this->trueUpEstimates($installation, $billingPeriod, $readingValue, $recordedBy);
            }

            $previous = $installation->readings()
                ->where('reading_purpose', 'BILLING')
                ->where('billing_period', '<', $billingPeriod->toDateString())
                ->orderByDesc('billing_period')->orderByDesc('id')->first(['reading_value', 'reading_date', 'billing_period']);
            $previousReading = $previous->reading_value ?? $installation->initial_reading;
            // Months are read in order on the dial too: September's reading cannot be taken before August's.
            if ($readingPurpose === 'BILLING' && $previous !== null && $readingDate->toDateString() < $previous->reading_date->toDateString()) {
                throw ValidationException::withMessages(['readingDate' => $previous->billing_period->format('F Y').'\'s reading was taken on '.$previous->reading_date->format('j M Y').': this one cannot be dated before it.']);
            }

            $minimumReading = $readingPurpose === 'BILLING' ? $previousReading : $installation->initial_reading;
            if (Decimal::compare($readingValue, (string) $minimumReading, 4) < 0) {
                throw ValidationException::withMessages(['currentReading' => $readingPurpose === 'BILLING'
                    ? 'Current reading cannot be lower than previous billing reading.'
                    : 'Monitoring reading cannot be lower than the meter initial reading.']);
            }

            if ($readingPurpose === 'BILLING') {
                $nextReading = $installation->readings()->where('reading_purpose', 'BILLING')
                    ->where('billing_period', '>', $billingPeriod->toDateString())
                    ->orderBy('billing_period')->orderBy('id')->value('reading_value');
                if ($nextReading !== null) {
                    throw ValidationException::withMessages(['billingPeriod' => 'A later month has already been billed. Backdated billing readings would change its consumption; use Reading Corrections instead.']);
                }
            }

            $sameDayReadingId = $installation->readings()->whereDate('reading_date', $readingDate->toDateString())->max('id');
            // An estimate is a deliberate administrator action: a check reading the same day must not block it.
            if ($estimateBasis === null && $sameDayReadingId !== null && (int) $sameDayReadingId !== $confirmedSameDayReadingId) {
                throw ValidationException::withMessages(['sameDayConfirmation' => 'A reading already exists for this meter on the selected date. Review it and confirm before saving another reading.']);
            }

            $reading = new MeterReading([
                'meter_installation_id' => $installation->id,
                'billing_period' => $billingPeriod->toDateString(),
                'reading_date' => $readingDate->toDateString(),
                'reading_value' => $readingValue,
                'reading_purpose' => $readingPurpose,
                'recorded_by' => $recordedBy->id,
                'notes' => $notes,
                'photo_path' => $photoPath,
                'is_estimated' => $estimateBasis !== null,
                'estimate_basis' => $estimateBasis,
            ]);
            $reading->forceFill(['operational_context' => $operationalContext])->save();

            if ($readingPurpose === 'MONITORING') {
                // A check asked for because the bill's reading looked wrong: record what the dial showed on that job.
                app(MeterRereadService::class)->recordResult($reading, $recordedBy);

                return null;
            }

            if (! $reading->is_estimated) {
                app(UrgentJobs::class)->meterRead((int) $installation->connection_id, $recordedBy);
            }

            return $this->billingService->createBill($reading, $previousReading);
        });
    }

    /**
     * The month a meter agent's billing reading is for. The agent cannot pick the month: it is the round's,
     * except for a replacement meter fitted after the round's month while that month is still unbilled. Then
     * its first reading is for the month it went on, which bills the months between. (Refused for the round's
     * month, the agent was told to do what they had just done. A round's month already billed on the old meter
     * stays as it is, and is refused as already billed.)
     */
    public function agentBillingMonth(MeterInstallation $installation, CarbonInterface $roundMonth): CarbonImmutable
    {
        $round = CarbonImmutable::parse($roundMonth->toDateString())->startOfMonth();
        $fitted = CarbonImmutable::parse($installation->installed_at->toDateString())->startOfMonth();
        if ($fitted->lessThanOrEqualTo($round)) {
            return $round;
        }
        $replacement = MeterInstallation::query()->where('connection_id', $installation->connection_id)->whereNotNull('removed_at')->exists();
        $roundBilled = Bill::query()->where('connection_id', $installation->connection_id)
            ->whereDate('billing_period', $round->toDateString())->where('status', '<>', BillStatus::Void->value)->exists();

        return $replacement && ! $roundBilled ? $fitted : $round;
    }

    /**
     * The months just before this one may have been billed on estimates. If the actual reading is lower
     * than an estimate, lower that estimate (earliest first) to the actual reading, so no month is
     * charged for more water than was really used. A higher actual reading needs nothing: this month's
     * bill charges the difference.
     */
    public function trueUpEstimates(MeterInstallation $installation, CarbonInterface $billingPeriod, string $actual, User $recordedBy): void
    {
        $estimates = [];
        $earlier = $installation->readings()->where('reading_purpose', 'BILLING')
            ->where('billing_period', '<', $billingPeriod->toDateString())
            ->orderByDesc('billing_period')->orderByDesc('id')->limit(24)->get();
        foreach ($earlier as $reading) {
            if (! $reading->is_estimated) {
                break;
            }
            $estimates[] = $reading;
        }
        foreach (array_reverse($estimates) as $estimate) {
            if (Decimal::compare($actual, (string) $estimate->reading_value, 4) >= 0) {
                continue;
            }
            try {
                $this->corrections->trueUpEstimate($estimate, $actual, $recordedBy);
            } catch (ValidationException $exception) {
                $why = collect($exception->errors())->flatten()->first();
                throw ValidationException::withMessages(['currentReading' => 'This reading is lower than the estimate billed for '
                    .$estimate->billing_period->format('F Y').', which could not be lowered to match: '.$why]);
            }
        }
    }
}

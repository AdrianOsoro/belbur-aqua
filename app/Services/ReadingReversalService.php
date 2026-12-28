<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\OfflineReading;
use App\Models\ReadingReversal;
use App\Models\SmsMessage;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes back a meter reading recorded by mistake (a demonstration, the wrong meter, the wrong month), with the
 * bill it made. A reading that is only mistyped is corrected instead (MeterReadingCorrectionService): a correction
 * always leaves a bill, with its standing fee, and the month counted as read.
 *
 * The reading and bill are moved, whole, into reading_reversals. Everything else then follows as if the reading had
 * not been recorded: the month can be read again, from the same starting reading; money paid on the bill goes to the
 * customer's other unpaid charges, oldest first, and what is left stays as credit (as when a correction lowers a
 * bill); texts about the bill that have not gone out are not sent. LedgerExport keeps exporting the bill from here,
 * so the nightly seal does not take a reversal for a bill deleted outside the app.
 *
 * Only the connection's latest billing reading, in an open month: a later bill counts its water from this one.
 */
final class ReadingReversalService
{
    public const MIN_REASON = 5;

    public const MAX_REASON = 500;

    /** Texts not handed to Africa's Talking yet (or failed, which can be sent again): not sent once the bill is gone. */
    private const NOT_SENT = [SmsMessage::HELD, SmsMessage::QUEUED, SmsMessage::PAUSED, SmsMessage::FAILED];

    private const MAY_HAVE_REACHED = [SmsMessage::SENT, SmsMessage::DELIVERED, SmsMessage::UNCONFIRMED];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly BillingPeriodService $periods,
        private readonly MeterRereadService $rereads,
        private readonly CollectionsWorklist $worklist,
    ) {}

    /**
     * What reversing this reading would do, or why it cannot be. Changes nothing.
     *
     * @return array{refused: string|null, value: string, month: string|null, bill_number: string|null, total: string|null, paid: string, waiting_texts: int, texted: bool, lowered_estimates: list<string>, state: string}
     */
    public function preview(MeterReading $reading): array
    {
        return DB::transaction(function () use ($reading) {
            $reading = MeterReading::query()->findOrFail($reading->id);
            $installation = MeterInstallation::query()->findOrFail($reading->meter_installation_id);
            $connection = Connection::query()->findOrFail($installation->connection_id);
            $bill = Bill::query()->where('meter_reading_id', $reading->id)->first();
            $texts = $bill === null ? new Collection : $this->texts($bill)->get();
            $paid = $this->paid($bill);

            return [
                'refused' => $this->refusal($reading, $installation, $connection, $bill, $texts),
                'value' => Decimal::quantity((string) $reading->reading_value),
                'month' => $reading->reading_purpose === 'MONITORING' ? null : $reading->billing_period->format('F Y'),
                'bill_number' => $bill?->bill_number,
                'total' => $bill === null ? null : (string) $bill->total_charges,
                'paid' => $paid,
                'waiting_texts' => $texts->whereIn('status', self::NOT_SENT)->count(),
                'texted' => $texts->whereIn('status', self::MAY_HAVE_REACHED)->isNotEmpty(),
                'lowered_estimates' => $this->loweredEstimates($reading),
                'state' => $this->state($reading, $bill, $paid),
            ];
        });
    }

    /** @param  string|null  $reviewedState  preview()'s state: refused if the reading, bill or money on it changed since */
    public function reverse(MeterReading $reading, User $actor, string $reason, ?string $reviewedState = null): ReadingReversal
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages(['reversalReason' => 'Say why the reading is being reversed (at least '.self::MIN_REASON.' characters).']);
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw ValidationException::withMessages(['reversalReason' => 'Keep the reason under '.self::MAX_REASON.' characters.']);
        }

        return DB::transaction(function () use ($reading, $actor, $reason, $reviewedState) {
            // The customer first, then subordinate rows: the one lock order of every financial writer.
            $gone = fn () => ValidationException::withMessages(['reversal' => 'This reading is no longer there: someone else may have reversed it. Nothing was changed.']);
            $stored = MeterReading::query()->find($reading->id) ?? throw $gone();
            $storedInstallation = MeterInstallation::query()->findOrFail($stored->meter_installation_id);
            $storedConnection = Connection::query()->findOrFail($storedInstallation->connection_id);
            $customer = Customer::query()->whereKey($storedConnection->customer_id)->lockForUpdate()->firstOrFail();
            $actor = Staff::admin($actor);
            $connection = Connection::query()->whereKey($storedConnection->id)->lockForUpdate()->firstOrFail();
            $installation = MeterInstallation::query()->whereKey($storedInstallation->id)->lockForUpdate()->firstOrFail();
            // Two administrators at once: the second waited for the customer, and finds it gone.
            $reading = MeterReading::query()->whereKey($stored->id)->lockForUpdate()->first() ?? throw $gone();
            if ($connection->customer_id !== $customer->id || $installation->connection_id !== $connection->id) {
                throw ValidationException::withMessages(['reversal' => 'The meter changed hands while the reading was being reversed. Please try again.']);
            }
            $bill = Bill::query()->where('meter_reading_id', $reading->id)->lockForUpdate()->first();
            // Locked, so a text cannot be handed over for sending while its bill is taken away.
            $texts = $bill === null ? new Collection : $this->texts($bill)->orderBy('id')->lockForUpdate()->get();
            if (($why = $this->refusal($reading, $installation, $connection, $bill, $texts)) !== null) {
                throw ValidationException::withMessages(['reversal' => $why]);
            }
            $paid = $this->paid($bill);
            if ($reviewedState !== null && $reviewedState !== $this->state($reading, $bill, $paid)) {
                throw ValidationException::withMessages(['reversal' => 'The reading, its bill or the money paid on it changed meanwhile. Nothing was changed: review it again.']);
            }

            $reversal = ReadingReversal::query()->create([
                'meter_reading_id' => $reading->id, 'bill_id' => $bill?->id,
                'customer_id' => $customer->id, 'connection_id' => $connection->id, 'meter_installation_id' => $installation->id,
                'reading_purpose' => $reading->reading_purpose ?? 'BILLING',
                'billing_period' => $reading->billing_period->toDateString(), 'reading_date' => $reading->reading_date->toDateString(),
                'reading_value' => (string) $reading->reading_value,
                'bill_number' => $bill?->bill_number, 'total_charges' => $bill === null ? null : (string) $bill->total_charges,
                'released_amount' => $paid, 'customer_texted' => $texts->whereIn('status', self::MAY_HAVE_REACHED)->isNotEmpty(),
                'snapshot' => $this->snapshot($reading, $bill),
                'reason' => $reason, 'reversed_by' => $actor->id, 'reversed_at' => BusinessDate::instant(BusinessDate::now()),
            ]);

            if ($bill !== null) {
                $texts->whereIn('status', self::NOT_SENT)->each(fn (SmsMessage $text) => $text->update(SmsMessage::skipped('Not sent: the reading was reversed, so its bill no longer exists.')));
                $this->rereads->withdrawForSubject('bill:'.$bill->id, 'Not needed: the reading was reversed.');
                $this->removeBill($bill);
            }
            // A phone's own copy: the reading it was saved as is gone. Set aside, so the phone sending it again (the
            // answer was lost) gets this answer instead of billing it a second time.
            OfflineReading::query()->where('meter_reading_id', $reading->id)->lockForUpdate()->get()->each(fn (OfflineReading $offline) => $offline->update([
                'status' => OfflineReading::DISCARDED, 'meter_reading_id' => null, 'held_reason' => 'Saved, then reversed by the office: '.$reason,
                'resolved_by' => $actor->id, 'resolved_at' => BusinessDate::instant(BusinessDate::now()),
            ]));
            MeterReadingCorrection::query()->where('meter_reading_id', $reading->id)->delete();
            $reading->delete();

            // The money that was on the bill pays the customer's other unpaid charges, as when a correction frees it.
            if ($bill !== null) {
                $this->payments->applyCustomerCredit($customer);
                // A disconnection job raised for this bill, on an account that no longer owes anything overdue.
                $this->worklist->cancelStaleDisconnectionJobs($customer->id);
            }
            // On the connection, so it shows on the customer's page.
            ActivityLog::record('reading reversed', $connection, [
                'reading' => [Decimal::quantity((string) $reversal->reading_value), null],
                ...($bill !== null ? ['bill' => [$bill->bill_number.', KES '.Decimal::format((string) $bill->total_charges), null]] : []),
            ], ($bill !== null ? 'Reading '.Decimal::quantity((string) $reversal->reading_value).' for '.$reversal->billing_period->format('F Y').' and its bill reversed: '
                : 'Check reading '.Decimal::quantity((string) $reversal->reading_value).' reversed: ').$reason);

            return $reversal;
        });
    }

    /**
     * Why this reading cannot be reversed, and what to do instead; null when it can.
     *
     * @param  Collection<int, SmsMessage>  $texts
     */
    private function refusal(MeterReading $reading, MeterInstallation $installation, Connection $connection, ?Bill $bill, Collection $texts): ?string
    {
        if ($installation->removed_at !== null) {
            return 'This meter has been replaced or retired since, and its last reading is where the next one starts. Correct the reading instead, or use an account adjustment.';
        }
        if ($connection->status === 'CLOSED') {
            return 'This connection is closed, so its readings are settled. Use an account adjustment instead.';
        }
        if ($reading->reading_purpose === 'MONITORING') {
            return $bill === null ? null : 'A check reading should not have a bill. Nothing was changed: contact support.';
        }
        $month = $reading->billing_period->format('F Y');
        $later = MeterReading::query()->where('reading_purpose', 'BILLING')->where('billing_period', '>', $reading->billing_period->toDateString())
            ->whereIn('meter_installation_id', MeterInstallation::query()->where('connection_id', $connection->id)->select('id'))
            ->orderBy('billing_period')->first(['billing_period']);
        if ($later !== null) {
            return $later->billing_period->format('F Y').' is already billed, and its water is counted from this reading. Correct this reading instead, or reverse the later one first.';
        }
        if ($this->periods->isClosed($reading->billing_period)) {
            return $month.' is closed. Reopen the month on Billing run to reverse this reading, or use an account adjustment in an open month.';
        }
        if ($bill === null) {
            return 'This billing reading has no bill, which should not happen. Nothing was changed: contact support.';
        }
        // (The discount is a credit on the account for this bill: with the bill gone it would be money for nothing.)
        if (DB::table('account_adjustments')->where('bill_id', $bill->id)->exists()) {
            return 'This bill earned an early payment discount, which is already on the account. Correct the reading instead.';
        }
        if ($texts->contains('status', SmsMessage::SENDING)) {
            return 'A text about this bill is being sent at this moment. Try again in a minute.';
        }

        return null;
    }

    /** @return Builder<SmsMessage> every text about the bill: its own, a corrected one, reminders */
    private function texts(Bill $bill): Builder
    {
        return SmsMessage::query()->whereIn('subject_type', ['bill', 'bill_correction', 'leak'])->where('subject_id', $bill->id);
    }

    /** @return numeric-string */
    private function paid(?Bill $bill): string
    {
        return $bill === null ? '0.00' : Decimal::normalize((string) $bill->paymentAllocations()->sum('amount'), 2);
    }

    /** What the administrator reviewed, to compare under the lock. */
    private function state(MeterReading $reading, ?Bill $bill, string $paid): string
    {
        return implode('|', [$reading->id, $reading->reading_value, $bill?->id, $bill?->total_charges, $paid]);
    }

    /**
     * Months whose estimated bill this reading lowered when it was recorded (ReadingService::trueUpEstimates). They
     * stay lowered: the next reading bills the difference. Said on the confirmation, so it is not a surprise.
     *
     * @return list<string>
     */
    private function loweredEstimates(MeterReading $reading): array
    {
        if ($reading->reading_purpose === 'MONITORING') {
            return [];
        }

        return array_values(MeterReadingCorrection::query()->join('meter_readings as r', 'r.id', '=', 'meter_reading_corrections.meter_reading_id')
            ->where('r.meter_installation_id', $reading->meter_installation_id)->where('r.billing_period', '<', $reading->billing_period->toDateString())
            ->where('meter_reading_corrections.created_at', '>=', $reading->created_at)->where('meter_reading_corrections.reason', 'like', 'Estimate trued up:%')
            ->orderBy('r.billing_period')->pluck('r.billing_period')
            ->map(fn ($month): string => CarbonImmutable::parse((string) $month)->format('F Y'))->unique()->all());
    }

    /**
     * Every row about to go, as the database holds it.
     *
     * @return array<string, mixed>
     */
    private function snapshot(MeterReading $reading, ?Bill $bill): array
    {
        // Values as strings (null stays null): "12.0000" read back as a number would be 12, and no longer the sealed bill.
        $rows = fn (string $table, string $column, mixed $ids): array => DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()
            ->map(fn (object $row): array => array_map(fn (mixed $value): ?string => match (true) {
                $value === null => null,
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            }, (array) $row))->all();
        $allocations = $bill === null ? [] : $rows('payment_allocations', 'bill_id', [$bill->id]);
        $allocationIds = array_column($allocations, 'id');

        return [
            'reading' => $rows('meter_readings', 'id', [$reading->id])[0],
            'corrections' => $rows('meter_reading_corrections', 'meter_reading_id', [$reading->id]),
            'bill' => $bill === null ? null : $rows('bills', 'id', [$bill->id])[0],
            // (By bill: a correction of the month before revised this bill too.)
            'bill_revisions' => $bill === null ? [] : $rows('bill_revisions', 'bill_id', [$bill->id]),
            'payment_allocations' => $allocations,
            'payment_allocation_adjustments' => $rows('payment_allocation_adjustments', 'payment_allocation_id', $allocationIds),
            'payment_allocation_operations' => $rows('payment_allocation_operations', 'payment_allocation_id', $allocationIds),
        ];
    }

    /** The bill and every row that points at it, all of them kept in the snapshot. */
    private function removeBill(Bill $bill): void
    {
        $allocations = DB::table('payment_allocations')->where('bill_id', $bill->id)->select('id');
        DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocations)->delete();
        DB::table('payment_allocation_adjustments')->whereIn('payment_allocation_id', $allocations)->delete();
        DB::table('payment_allocations')->where('bill_id', $bill->id)->delete();
        DB::table('bill_revisions')->where('bill_id', $bill->id)->delete();
        $bill->delete();
    }
}

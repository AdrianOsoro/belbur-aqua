<?php

namespace App\Services;

use App\Models\User;
use App\Queries\CashUp;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records cash taken to the bank. Administrators only. */
class CashDepositService
{
    /**
     * @param  bool  $moreThanOnHand  the administrator confirmed banking more than the cash the app shows on hand
     *                                (a typo of 50,000 for 5,000 otherwise left the cash-up negative for good)
     */
    /** Whether the last record() found the slip already recorded (by someone else, or a repeat). */
    public bool $lastWasReplay = false;

    public function record(CarbonInterface $date, string $amount, string $reference, User $actor, ?string $notes = null, bool $moreThanOnHand = false): int
    {
        $this->lastWasReplay = false;
        if (preg_match('/\.\d{3,}\s*\z/', trim($amount)) === 1) {
            throw ValidationException::withMessages(['depositAmount' => 'Enter the amount in shillings and cents (at most 2 decimals).']);
        }
        try {
            $amount = Decimal::nonNegative(trim($amount), 2);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['depositAmount' => 'Enter the amount banked.']);
        }
        if (Decimal::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['depositAmount' => 'Enter the amount banked.']);
        }
        if (trim($reference) === '') {
            throw ValidationException::withMessages(['depositReference' => 'Enter the deposit slip or bank reference.']);
        }
        if (BusinessDate::isFuture($date)) {
            throw ValidationException::withMessages(['depositDate' => 'The date cannot be in the future.']);
        }
        if (BusinessDate::isLongAgo($date)) {
            throw ValidationException::withMessages(['depositDate' => 'The deposit date '.BusinessDate::LONG_AGO_MESSAGE]);
        }

        return DB::transaction(function () use ($date, $amount, $reference, $actor, $notes, $moreThanOnHand) {
            $actor = Staff::admin($actor);
            // One drawer: deposits are checked and recorded one at a time (two admins each banked 800 of 1,000).
            self::lockCashbook();
            // A deposit slip is banked once: the same slip again (a retry after a lost reply, a double entry) is
            // the deposit already recorded, not a second one that takes the cash out twice.
            $same = DB::table('cash_deposits')->whereRaw('UPPER(TRIM(bank_reference)) = ?', [mb_strtoupper(trim($reference))])->first();
            if ($same !== null) {
                if ((string) $same->deposited_on === $date->toDateString() && Decimal::compare((string) $same->amount, $amount) === 0) {
                    $this->lastWasReplay = true;

                    return (int) $same->id;
                }
                throw ValidationException::withMessages(['depositReference' => 'Slip '.trim($reference).' is already recorded (KES '.Decimal::format((string) $same->amount).' on '.CarbonImmutable::parse((string) $same->deposited_on)->format('j M Y').').']);
            }
            // Not into a closed month: its cash-up and journal (cash banked) changed after it went to the accountant.
            if (app(BillingPeriodService::class)->isClosed($date)) {
                throw ValidationException::withMessages(['depositDate' => $date->format('F Y').' is closed: date the deposit in an open month, or reopen the month.']);
            }
            // The least cash on hand from that day to now, over every cash movement: a back-dated deposit lowers
            // every later day, including one where a refund already took cash out.
            $onHand = app(CashUp::class)->lowestCashOnHandFrom($date);
            if (! $moreThanOnHand && Decimal::compare($amount, (string) $onHand) > 0) {
                throw ValidationException::withMessages(['depositAmount' => 'That is more than the KES '.Decimal::format((string) $onHand).' cash not yet banked on '.$date->format('j M Y').' and since'
                    .'. Check the amount; if it is right (cash recorded on a later day, or from elsewhere), tick the box and record it again.']);
            }
            $id = DB::table('cash_deposits')->insertGetId([
                'deposited_on' => $date->toDateString(), 'amount' => $amount, 'bank_reference' => mb_substr(trim($reference), 0, 100),
                'notes' => filled($notes) ? trim((string) $notes) : null, 'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            ActivityLog::record('banked', null, [], 'Cash banked: KES '.Decimal::format($amount).' ('.trim($reference).')');

            return $id;
        });
    }

    /** Serializes everything that takes cash out of the drawer, for the rest of the transaction. */
    public static function lockCashbook(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtext('belbur-cashbook'))");
    }

    /** Take back a deposit entered by mistake (the wrong amount or day): it is removed and the removal logged. */
    public function remove(int $depositId, User $actor, string $reason): void
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['removeReason' => 'Say why this deposit is removed.']);
        }
        DB::transaction(function () use ($depositId, $actor, $reason) {
            $actor = Staff::admin($actor);
            $deposit = DB::table('cash_deposits')->where('id', $depositId)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['removeReason' => 'That deposit no longer exists.']);
            // Not one in a closed month: that month's cash banked changed after it went to the accountant.
            if (app(BillingPeriodService::class)->isClosed(CarbonImmutable::parse((string) $deposit->deposited_on))) {
                throw ValidationException::withMessages(['removeReason' => CarbonImmutable::parse((string) $deposit->deposited_on)->format('F Y').' is closed: reopen the month to remove this deposit.']);
            }
            DB::table('cash_deposits')->where('id', $depositId)->delete();
            ActivityLog::record('deposit removed', null, [], 'Cash deposit removed by '.$actor->name.': KES '.Decimal::format((string) $deposit->amount)
                .' ('.$deposit->bank_reference.', '.$deposit->deposited_on.'). Reason: '.trim($reason));
        });
    }
}

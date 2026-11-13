<?php

namespace App\Services;

use App\Models\User;
use App\Queries\CashUp;
use App\Support\ActivityLog;
use App\Support\BusinessDate;
use App\Support\Decimal;
use App\Support\Staff;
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
    public function record(CarbonInterface $date, string $amount, string $reference, User $actor, ?string $notes = null, bool $moreThanOnHand = false): int
    {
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

        return DB::transaction(function () use ($date, $amount, $reference, $actor, $notes, $moreThanOnHand) {
            $actor = Staff::admin($actor);
            $onHand = app(CashUp::class)->day($date)['cashOnHand'];
            if (! $moreThanOnHand && Decimal::compare($amount, $onHand) > 0) {
                throw ValidationException::withMessages(['depositAmount' => 'That is more than the KES '.Decimal::format($onHand).' cash not yet banked on '.$date->format('j M Y')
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
            DB::table('cash_deposits')->where('id', $depositId)->delete();
            ActivityLog::record('deposit removed', null, [], 'Cash deposit removed by '.$actor->name.': KES '.Decimal::format((string) $deposit->amount)
                .' ('.$deposit->bank_reference.', '.$deposit->deposited_on.'). Reason: '.trim($reason));
        });
    }
}

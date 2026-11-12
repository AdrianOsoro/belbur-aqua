<?php

namespace App\Services;

use App\Models\User;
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
    public function record(CarbonInterface $date, string $amount, string $reference, User $actor, ?string $notes = null): int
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

        return DB::transaction(function () use ($date, $amount, $reference, $actor, $notes) {
            $actor = Staff::admin($actor);
            $id = DB::table('cash_deposits')->insertGetId([
                'deposited_on' => $date->toDateString(), 'amount' => $amount, 'bank_reference' => mb_substr(trim($reference), 0, 100),
                'notes' => filled($notes) ? trim((string) $notes) : null, 'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            ActivityLog::record('banked', null, [], 'Cash banked: KES '.Decimal::format($amount).' ('.trim($reference).')');

            return $id;
        });
    }
}

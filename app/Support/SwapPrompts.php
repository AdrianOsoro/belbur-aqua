<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * "Did you mean 1245?": the reading screens ask it when two neighbouring digits look swapped (belbur-rules'
 * likely_swap, as WebAssembly, the same rule as meter-patterns' nightly scan). This keeps what the agent did
 * next, so the office can see whether the question helps: shown on System health, under Rust tools.
 */
final class SwapPrompts
{
    public const DAYS = 90;

    /** A reading as typed (up to eight digits and four decimals): anything else from a phone is not recorded. */
    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/', $value) === 1;
    }

    /** What the saved reading says about the question: the suggestion, what was typed, or something else. */
    public static function outcome(string $typed, string $suggested, string $saved): string
    {
        return match (true) {
            Decimal::compare($saved, $suggested) === 0 => 'corrected',
            Decimal::compare($saved, $typed) === 0 => 'kept',
            default => 'changed',
        };
    }

    /**
     * Keep one prompt and what came of it. Never stops a reading being saved: a prompt that cannot be kept is
     * dropped.
     */
    public static function record(int $userId, int $connectionId, int $installationId, string $source, string $typed,
        string $suggested, string $saved, ?int $meterReadingId = null, ?int $offlineReadingId = null): void
    {
        if (! self::valid($typed) || ! self::valid($suggested) || Decimal::compare($typed, $suggested) === 0) {
            return;
        }
        try {
            DB::table('reading_swap_prompts')->insertOrIgnore([
                'user_id' => $userId, 'connection_id' => $connectionId, 'meter_installation_id' => $installationId,
                'source' => $source, 'typed' => $typed, 'suggested' => $suggested, 'saved' => $saved,
                'outcome' => self::outcome($typed, $suggested, $saved),
                'meter_reading_id' => $meterReadingId, 'offline_reading_id' => $offlineReadingId,
                'created_at' => BusinessDate::instant(BusinessDate::now()),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array{shown: int, corrected: int, kept: int, changed: int} over the last DAYS days */
    public static function summary(): array
    {
        $counts = DB::table('reading_swap_prompts')->where('created_at', '>=', BusinessDate::instant(BusinessDate::now()->subDays(self::DAYS)))
            ->selectRaw('outcome, COUNT(*) AS n')->groupBy('outcome')->pluck('n', 'outcome');
        $summary = ['corrected' => (int) ($counts['corrected'] ?? 0), 'kept' => (int) ($counts['kept'] ?? 0), 'changed' => (int) ($counts['changed'] ?? 0)];

        return ['shown' => array_sum($summary)] + $summary;
    }
}

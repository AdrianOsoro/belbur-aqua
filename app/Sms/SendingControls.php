<?php

namespace App\Sms;

use App\Models\SmsMessage;
use App\Support\BusinessDate;

/**
 * Safety switches on Administration → Settings → Text messages, checked just before each text goes out:
 * pause everything, a daily ceiling, and test mode (only staff phones receive real texts).
 */
final class SendingControls
{
    /** Why a text must wait instead of going out now, or null when it may be sent. */
    public static function holdReason(): ?string
    {
        if ((bool) config('sms.paused')) {
            return 'Held: sending is paused (Settings → Text messages).';
        }
        $limit = (int) config('sms.daily_limit', 0);
        if ($limit > 0 && self::sentToday() >= $limit) {
            return "Held: today's limit of {$limit} texts was reached (Settings → Text messages).";
        }

        return null;
    }

    /** Texts handed to the provider today (business day), whatever happened to them afterwards. */
    public static function sentToday(): int
    {
        // sent_at holds UTC without a zone: compare with the business midnight in UTC (comparing with the
        // Nairobi time itself left the limit off between midnight and 3 am).
        return SmsMessage::query()->where('sent_at', '>=', BusinessDate::today()->startOfDay()->utc()->format('Y-m-d H:i:s'))
            ->where('status', '!=', SmsMessage::LOGGED)->count();
    }

    /** In test mode, whether this number must not receive a real text. */
    public static function blockedByTestMode(string $phone): bool
    {
        return (bool) config('sms.test_mode') && ! in_array($phone, self::testNumbers(), true);
    }

    /** @return list<string> the staff phones that receive texts in test mode, as +2547… */
    public static function testNumbers(): array
    {
        $phones = [];
        foreach (preg_split('/[,;\r\n]+/', (string) config('sms.test_numbers', '')) ?: [] as $chunk) {
            // "0712 345 678" is one number written with spaces; "0712345678 0722000000" is two separated by one.
            $whole = PhoneNumber::kenyan(trim($chunk));
            foreach ($whole !== null ? [$whole] : array_map(PhoneNumber::kenyan(...), preg_split('/\s+/', trim($chunk)) ?: []) as $phone) {
                if ($phone !== null) {
                    $phones[] = $phone;
                }
            }
        }

        return array_values(array_unique($phones));
    }
}
